<?php
declare (strict_types = 1);

namespace app\common\logic;

/**
 * 富文本白名单净化（全站共用）。
 *
 * 模板里 raw 输出 / htmlspecialchars_decode 会跳过模板引擎默认转义，
 * 因此必须在服务端先做「标签白名单 + 属性白名单 + URL 协议白名单」净化。
 */
class HtmlSanitizer
{
    /** 允许保留的展示型标签 */
    private const TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li',
        'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'a', 'img',
        'table', 'thead', 'tbody', 'tr', 'td', 'th', 'span', 'div',
        'pre', 'code', 'hr', 'video', 'audio', 'source',
    ];

    /** 这些标签连同内容一并丢弃（strip_tags 兜底后仍可能由 DOM 重新解析出来） */
    private const DROP = [
        'script', 'style', 'iframe', 'object', 'embed', 'form', 'input',
        'link', 'meta', 'base', 'svg', 'math', 'template',
    ];

    /** 「简短富文本」标签白名单：门店介绍/协议摘要等只允许基础排版 */
    private const BRIEF_TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li'];

    private const URL_ATTRS = ['href', 'src', 'poster'];

    public static function clean($html): string
    {
        $html = (string)($html ?? '');
        if ($html === '') {
            return '';
        }
        // 纯文本快速返回，避免列表页逐条做 DOM 解析
        if (strpos($html, '<') === false) {
            return $html;
        }

        // 先剥掉白名单外的标签（保留文本内容），再交给 DOM 清理属性与协议
        $html = strip_tags($html, '<' . implode('><', self::TAGS) . '>');

        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML(
            '<?xml encoding="UTF-8"><div id="__san_root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $xpath = new \DOMXPath($dom);
        $root = $xpath->query('//div[@id="__san_root"]')->item(0);
        if (!$root) {
            return '';
        }

        foreach (iterator_to_array($xpath->query('//*')) as $node) {
            if (!($node instanceof \DOMElement)) {
                continue;
            }
            $tag = strtolower($node->tagName);
            if (in_array($tag, self::DROP, true)) {
                if ($node->parentNode) {
                    $node->parentNode->removeChild($node);
                }
                continue;
            }
            foreach (iterator_to_array($node->attributes) as $attr) {
                $name = strtolower($attr->name);
                $allowed = $name === 'class'
                    || ($tag === 'a' && in_array($name, ['href', 'title', 'target'], true))
                    || ($tag === 'img' && in_array($name, ['src', 'alt', 'title', 'width', 'height'], true))
                    || ($tag === 'video' && in_array($name, ['src', 'poster', 'controls', 'width', 'height', 'preload', 'muted', 'loop', 'autoplay'], true))
                    || ($tag === 'audio' && in_array($name, ['src', 'controls', 'preload', 'muted', 'loop', 'autoplay'], true))
                    || ($tag === 'source' && in_array($name, ['src', 'type'], true));
                if (!$allowed
                    || (in_array($name, self::URL_ATTRS, true) && !self::safeUrl($attr->value))) {
                    $node->removeAttributeNode($attr);
                }
            }
        }

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }

        return $out;
    }

    /**
     * 简短富文本净化（标签白名单 + 属性全剥离）
     *
     * 与 clean() 的差别：不接受任何属性（含 href/src/style/on*），适合门店介绍这类
     * 「只允许基础排版」的字段，从根上避免富文本成为 XSS 入口。
     * 需要链接/图片/内联样式的富文本仍走 clean() 或 common\service\Html。
     */
    public static function cleanBrief($html): string
    {
        $html = (string)($html ?? '');
        if ($html === '') {
            return '';
        }
        if (strpos($html, '<') === false) {
            return $html;
        }
        // script / style 连内容一起删，避免标签被剥离后残留脚本文本
        $html = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', '', $html);
        $html = strip_tags($html, '<' . implode('><', self::BRIEF_TAGS) . '>');
        // strip_tags 会保留属性，这里二次剥离，只留纯标签
        $html = preg_replace('#<([a-z0-9]+)(\s[^>]*)?/?>#i', '<$1>', $html);

        return trim((string)$html);
    }

    /** 只放行相对地址、锚点与 http(s) 绝对地址，拒绝 javascript:/data: 等协议 */
    private static function safeUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || $url[0] === '#') {
            return true;
        }
        // 协议相对地址（//evil.com）同样是外链，不能当作站内相对路径放过
        if (str_starts_with($url, '//')) {
            return false;
        }
        // 不含协议的相对路径直接放行
        if (!preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url)) {
            return true;
        }

        return (bool)preg_match('#^https?://#i', $url);
    }
}