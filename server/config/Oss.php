<?php
/**
 * Oss.php —— 阿里云 OSS 上传（V1 签名，不依赖 SDK）
 *
 * 背景：小程序真机要求 <image> 走 https，而 139 上只有 http。
 *      上传落盘后同步一份到 OSS（bucket 公共读），接口返回 https 的 OSS 地址。
 * 上传走 internal 端点（同 region ECS 内网，不计流量费），对外访问用公网域名。
 */
if (!function_exists("oss_config")) {
    function oss_config() {
        return array(
            "ak"          => "" . (getenv("OSS_AK") ?: "") . "",
            "sk"          => "" . (getenv("OSS_SK") ?: "") . "",
            "bucket"      => "simplejiufu",
            "host_upload" => "simplejiufu.oss-cn-shanghai-internal.aliyuncs.com",
            "host_public" => "simplejiufu.oss-cn-shanghai.aliyuncs.com",
        );
    }
}

if (!function_exists("oss_put_file")) {
    /**
     * 把本地文件传到 OSS
     * @return string|false 成功返回公网 https URL
     */
    function oss_put_file($localPath, $key, $contentType = null) {
        if (!is_file($localPath)) return false;
        $c = oss_config();
        $content = @file_get_contents($localPath);
        if ($content === false) return false;

        $ctype = $contentType;
        if (!$ctype) {
            $ctype = function_exists("mime_content_type") ? mime_content_type($localPath) : "";
            if (!$ctype) $ctype = "application/octet-stream";
        }

        $date = gmdate("D, d M Y H:i:s \G\M\T");
        $md5  = base64_encode(md5($content, true));
        $sts  = "PUT\n" . $md5 . "\n" . $ctype . "\n" . $date . "\n/" . $c["bucket"] . "/" . $key;
        $sig  = base64_encode(hash_hmac("sha1", $sts, $c["sk"], true));

        $ch = curl_init("http://" . $c["host_upload"] . "/" . $key);
        curl_setopt_array($ch, array(
            CURLOPT_CUSTOMREQUEST  => "PUT",
            CURLOPT_POSTFIELDS     => $content,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => array(
                "Date: " . $date,
                "Content-Type: " . $ctype,
                "Content-MD5: " . $md5,
                "Authorization: OSS " . $c["ak"] . ":" . $sig,
            ),
        ));
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($code !== 200) {
            error_log("[oss_put_file] http=" . $code . " err=" . $err . " key=" . $key . " resp=" . substr((string)$resp, 0, 300));
            return false;
        }
        return "https://" . $c["host_public"] . "/" . $key;
    }
}
