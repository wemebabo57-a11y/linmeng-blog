<?php
/** 看板娘回复的显示规范；保留正文内部换行和缩进。 */
if (!defined('APP_ROOT')) {
    die('Access Denied');
}

class Live2dChat {
    public static function trimReplyStart($text) {
        $text = (string)$text;
        $clean = preg_replace('/\A[\s\x{FEFF}\x{200B}]+/u', '', $text);
        return $clean === null ? ltrim($text) : $clean;
    }
}
