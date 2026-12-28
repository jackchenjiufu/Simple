<?php
/**
 * sensitive_words_helper.php — 评论敏感词过滤（词表与 messages.php 保持一致）
 */
if (!function_exists('containsSensitiveWord')) {
    /** 简单敏感词过滤（命中返回 true） */
    function containsSensitiveWord($content) {
        $words = array('赌博', '博彩', '代开发票', '办证', '裸聊', '约炮', '枪支', '毒品', '传销', '刷单');
        foreach ($words as $w) {
            if (mb_strpos($content, $w) !== false) return true;
        }
        return false;
    }
}
