#!/usr/bin/env python3
"""
热搜抓取 → 本地 MySQL
抓取微博热榜 + 抖音热榜，存入本地数据库
"""

import os
import urllib.request
import json
import pymysql
from datetime import datetime
import sys
sys.stdout.reconfigure(encoding='utf-8')

# ======== 配置 ========
DB_CONFIG = {
    "host": os.environ.get("HOTSEARCH_DB_HOST", "127.0.0.1"),
    "port": int(os.environ.get("HOTSEARCH_DB_PORT", "3306")),
    "user": os.environ.get("HOTSEARCH_DB_USER", "root"),
    "password": os.environ.get("HOTSEARCH_DB_PASS", ""),
    "database": os.environ.get("HOTSEARCH_DB_NAME", "RBserver"),
    "charset": "utf8mb4",
}

API_WEIBO = "https://v2.xxapi.cn/api/weibohot"
API_DOUYIN = "https://v2.xxapi.cn/api/douyinhot"

USER_AGENT = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36"
TIMEOUT = 15


# ======== 抓取 ========
def fetch_api(url):
    req = urllib.request.Request(url, headers={"User-Agent": USER_AGENT})
    resp = urllib.request.urlopen(req, timeout=TIMEOUT)
    return json.loads(resp.read().decode("utf-8"))


def parse_weibo(raw) -> list:
    """解析微博热榜API返回"""
    items = raw.get("data", [])
    if not items and isinstance(raw.get("list"), list):
        items = raw["list"]
    result = []
    for i, item in enumerate(items[:100]):
        result.append({
            "rank": item.get("index", item.get("position", i + 1)),
            "title": item.get("title", item.get("word", item.get("name", ""))),
            "heat": str(item.get("hot", item.get("heat", item.get("hot_value", "")))),
            "url": item.get("url", f"https://s.weibo.com/weibo?q={item.get('title', '')}"),
        })
    return result


def parse_douyin(raw) -> list:
    """解析抖音热榜API返回"""
    items = raw.get("data", [])
    if not items and isinstance(raw.get("list"), list):
        items = raw["list"]
    result = []
    for i, item in enumerate(items[:100]):
        result.append({
            "rank": item.get("position", item.get("index", i + 1)),
            "title": item.get("word", item.get("title", item.get("name", ""))),
            "heat": str(item.get("hot_value", item.get("hot", item.get("heat", "")))),
            "url": item.get("url", f"https://www.douyin.com/hot/{item.get('word', '')}"),
        })
    return result


# ======== 入库 ========
def save_to_db(platform: str, data: list):
    conn = pymysql.connect(**DB_CONFIG)
    try:
        with conn.cursor() as cur:
            now = datetime.now()
            sql = "INSERT INTO hotsearch (platform, `rank`, title, heat, url, crawled_at) VALUES (%s, %s, %s, %s, %s, %s)"
            rows = [(platform, d["rank"], d["title"], d["heat"], d["url"], now) for d in data]
            cur.executemany(sql, rows)
        conn.commit()
        print(f"  ✅ {platform}: 存入 {len(data)} 条")
    finally:
        conn.close()


# ======== 主流程 ========
def main():
    print(f"📡 热搜抓取开始 — {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}\n")

    # 微博
    try:
        print("🔴 抓取微博热榜...")
        raw = fetch_api(API_WEIBO)
        data = parse_weibo(raw)
        if data:
            save_to_db("微博", data)
        else:
            print("  ⚠️ 微博数据为空")
    except Exception as e:
        print(f"  ❌ 微博抓取失败: {e}")

    # 抖音
    try:
        print("🎵 抓取抖音热榜...")
        raw = fetch_api(API_DOUYIN)
        data = parse_douyin(raw)
        if data:
            save_to_db("抖音", data)
        else:
            print("  ⚠️ 抖音数据为空")
    except Exception as e:
        print(f"  ❌ 抖音抓取失败: {e}")

    print(f"\n✅ 完成 — {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}")


if __name__ == "__main__":
    main()
