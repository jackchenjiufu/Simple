<?php
/**
 * ImageFingerprint.php - 感知哈希指纹(PHP + GD,零扩展依赖)
 *
 * - phash():  感知哈希,32x32 灰度 -> 2D-DCT 取左上 8x8 低频 -> 64bit(抗压缩/缩放/轻微改动)
 * - dhash():  差异哈希,9x8 灰度 -> 相邻像素比较 -> 64bit(极快,抗亮度变化)
 * - hamming():汉明距离,<8 判相似,<5 基本同一张
 *
 * DCT 只计算前 8 行/列系数(数学等价于全 DCT 后截取低频,省 98% 运算)
 */
class ImageFingerprint
{
    /** 计算 pHash,返回 16 位 hex(64bit);失败返回 null */
    public static function phash($imagePath)
    {
        $gray = self::loadGray($imagePath, 32, 32);
        if ($gray === null) return null;
        $dct = self::dctLowFreq($gray, 32, 8);
        $mean = array_sum($dct) / 64;
        $bits = '';
        foreach ($dct as $row) {
            foreach ($row as $v) $bits .= ($v > $mean) ? '1' : '0';
        }
        return self::bitsToHex($bits);
    }

    /** 计算 dHash,返回 16 位 hex(64bit);失败返回 null */
    public static function dhash($imagePath)
    {
        $gray = self::loadGray($imagePath, 9, 8);
        if ($gray === null) return null;
        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= ($gray[$y][$x] > $gray[$y][$x + 1]) ? '1' : '0';
            }
        }
        return self::bitsToHex($bits);
    }

    /** 汉明距离(两个 16 位 hex 指纹) */
    public static function hamming($a, $b)
    {
        if (!$a || !$b) return PHP_INT_MAX;
        $d = 0;
        for ($i = 0; $i < 16; $i++) {
            $x = hexdec($a[$i]) ^ hexdec($b[$i]);
            $d += substr_count(decbin($x), '1');
        }
        return $d;
    }

    /* ---------- 内部 ---------- */

    /** 加载图片 -> 缩放 -> 灰度矩阵;失败返回 null */
    private static function loadGray($path, $w, $h)
    {
        if (!is_file($path)) return null;
        $info = @getimagesize($path);
        if (!$info) return null;
        $src = null;
        switch ($info[2]) {
            case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($path); break;
            case IMAGETYPE_PNG:  $src = @imagecreatefrompng($path);  break;
            case IMAGETYPE_GIF:  $src = @imagecreatefromgif($path);  break;
            case IMAGETYPE_WEBP: $src = @imagecreatefromwebp($path); break;
            case IMAGETYPE_BMP:  $src = @imagecreatefrombmp($path);  break;
        }
        if (!$src) return null;
        $dst = imagecreatetruecolor($w, $h);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));
        imagedestroy($src);
        $gray = array();
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgb = imagecolorat($dst, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $gray[$y][$x] = 0.299 * $r + 0.587 * $g + 0.114 * $b;
            }
        }
        imagedestroy($dst);
        return $gray;
    }

    /**
     * 二维 DCT-II,只输出左上 k x k 低频系数
     * @param array $m  N x N 灰度矩阵
     * @param int   $N  输入尺寸
     * @param int   $k  输出低频尺寸
     */
    private static function dctLowFreq($m, $N, $k)
    {
        // 预计算 cos 查表,避免每图 1 万次 cos()
        static $cosTab = null;
        if ($cosTab === null) {
            $cosTab = array();
            for ($u = 0; $u < $k; $u++) {
                for ($n = 0; $n < $N; $n++) {
                    $cosTab[$u][$n] = cos((2 * $n + 1) * $u * M_PI / (2 * $N));
                }
            }
        }
        // 行变换:N 行 x k 系数
        $rows = array();
        for ($y = 0; $y < $N; $y++) {
            for ($u = 0; $u < $k; $u++) {
                $sum = 0.0;
                for ($x = 0; $x < $N; $x++) $sum += $m[$y][$x] * $cosTab[$u][$x];
                $rows[$y][$u] = ($u == 0 ? sqrt(1.0 / $N) : sqrt(2.0 / $N)) * $sum;
            }
        }
        // 列变换:k 行 x k 系数
        $out = array();
        for ($v = 0; $v < $k; $v++) {
            $cv = ($v == 0 ? sqrt(1.0 / $N) : sqrt(2.0 / $N));
            for ($u = 0; $u < $k; $u++) {
                $sum = 0.0;
                for ($y = 0; $y < $N; $y++) $sum += $rows[$y][$u] * $cosTab[$v][$y];
                $out[$v][$u] = $cv * $sum;
            }
        }
        return $out;
    }

    /** 64 位 bit 串 -> 16 位 hex */
    private static function bitsToHex($bits)
    {
        $hex = '';
        for ($i = 0; $i < 64; $i += 4) {
            $hex .= dechex(bindec(substr($bits, $i, 4)));
        }
        return $hex;
    }
}
