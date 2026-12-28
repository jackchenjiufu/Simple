# io-service · 汇控 4 入 4 出数字量模块接入

把 67 元那台汇控 HK（RJ45 版）4DI/4DO 模块接进 DOO App「监控 → 开关控制」页签。

## 架构（一段链路，四段）

```
DOO App (uni-app)
  └─ POST/GET  /doo/server/api/v3/monitor/io/*        ← 鉴权：DOO auth_token
       └─ nginx 7070 → NestJS 127.0.0.1:3100         ← server-node 的 monitor 模块代理
            └─ 139:127.0.0.1:19097                    ← 盒子反隧道（box-io-tunnel.service）
                 └─ 盒子 127.0.0.1:8096               ← 本目录 io_service.py
                      └─ Modbus TCP 设备:8234         ← 汇控模块（默认 IP 见 io_service.py 的 IO_HOST 默认值）
```

为什么绕这一圈：设备在内网、139 在公网、App 在手机。盒子常在线且已有 7 条反隧道，
复用它最省事，且 Modbus 只允许 3 个客户端 —— 收敛成「盒子独占一条连接」，
App/面板/调试工具都走 HTTP，不会互踢。

## 设备侧关键参数（手册实测）

| 项 | 值 |
|---|---|
| 协议 | 标准 Modbus TCP，功能码 01/02/03/04/05/06/0F/10 |
| 默认 IP / 端口 | 端口 `8234`（不是 502）；IP 默认值见 `io_service.py` 的 `IO_HOST` |
| 模式 | TCP Server，**最多 3 个客户端** |
| 线圈（0000H~） | 输出开关；写 `FF00`=开、`0000`=关 |
| 离散输入（0000H~） | 输入状态，只读 |
| 保持寄存器 0000H~002FH | 通道控制，值 >1 时是延时 (N-1)×0.01 秒 |
| 保持寄存器 0030H | 通讯检测：N×0.1 秒无通讯则全关（掉电保存） |
| 保持寄存器 0031H | 输入主动上传：1=变化即推，>1=定时推 |
| 保持寄存器 0096H~00C6H | 通道工作模式：0普通 1联动 2点动 3循环 4自动复位 |

⚠️ 手册里「线圈最多 72 路 / 输入 64 路」是系列上限，4 路型号只有 0000H~0003H 有效。

## 部署（盒子，地址按实际环境填写）

```bash
# 文件
/opt/io-service/io_service.py
/etc/systemd/system/io-service.service        # LISTEN_PORT=8096, IO_HOST=<IO_DEVICE_IP>
/etc/systemd/system/box-io-tunnel.service     # -R 127.0.0.1:19097:127.0.0.1:8096

systemctl daemon-reload
systemctl enable --now io-service box-io-tunnel
```

接口（盒子本机）：

```bash
curl http://127.0.0.1:8096/health
curl http://127.0.0.1:8096/io/status
curl -X POST -d '{"ch":1,"on":true}' -H 'Content-Type: application/json' http://127.0.0.1:8096/io/output
curl -X POST -d '{"on":false}' -H 'Content-Type: application/json' http://127.0.0.1:8096/io/all
```

App 侧接口（经 Nest，需 `Authorization: Bearer <token>`）：

```
GET  /doo/server/api/v3/monitor/io/status
POST /doo/server/api/v3/monitor/io/output   {"ch":1,"on":true}
POST /doo/server/api/v3/monitor/io/all      {"on":false}
```

## 🔴 设备到手后必须做的一步

设备默认 IP（见 `io_service.py` 的 `IO_HOST` 默认值）和家里 / 农场的内网网段都不在同一个网段，**未调整前必然连不上**（返回 `online:false, error:重连后仍失败: timed out`，这是正常的）。

两条路：

1. **改设备 IP**（推荐）：用汇控自带的测试软件把设备设成所在网段的地址，然后改
   `/etc/systemd/system/io-service.service` 里的 `Environment=IO_HOST=...`，`systemctl daemon-reload && restart io-service`。
2. **给盒子加同段地址**（不改设备）：
   ```bash
   ip addr add <同网段地址>/24 dev end0
   # 持久化到 /etc/network/interfaces 或 armbian netplan
   ```
   盒子只有一个网口 `end0`，加个 alias IP 就能直连设备，但设备就永远孤岛在那个 /24。

手册里没写改 IP 的具体方法 —— 只能靠汇控测试软件（手册 3.1 节有下载入口）或问客服要。

## 实现上的两个坑（已踩）

1. **启动时探测失败不能崩进程**。第一版把 `_connect()` 放在 `try` 外面，设备不在时
   `TimeoutError` 直接冒到 `main()`（只 catch `ModbusError`）→ systemd 每 5 秒重启一次、
   端口刚 listen 又关掉，表面看 `active` 但 `curl` 一直 refused。
   修法：`_connect()` 移进 `try`，且 handler/main 一律 `except Exception`。
2. **盒子侧业务错误是 HTTP 200 + body.code=502**。Nest 若直接透传，App 的 `api()`
   只认外层 `code===200`，会把失败当成功（开关弹回来了但没提示）。
   `monitor.service.ts` 里用 `ioGuard()` 把 `code!==200` 翻成 400，App 才能 catch 到并 toast。

## 本地无设备时怎么测

```bash
python mock_device.py 15020            # 假 Modbus 从站（DI=1,0,0,1）
IO_HOST=127.0.0.1 IO_PORT=15020 LISTEN_PORT=18098 python io_service.py
curl http://127.0.0.1:18098/io/status  # {"online":true,"inputs":[1,0,0,1],...}
```

## 前端

- `pages/monitor/index.vue` 顶部第 5 个页签「开关控制」，进页签即拉一次 + 3 秒轮询，离开页签/切页/隐藏都停表
- `utils/monitor-api.js`：`fetchIoStatus` / `setIoOutput` / `setIoAll`
- 布局：上半卡「输入」四行（绿点=已触发），下半卡「输出」四行（原生 switch，主色 #1B44A6）+ 右上「全开 / 全关」
- 设备离线时显示错误卡 + 重试，开关置灰不可点
