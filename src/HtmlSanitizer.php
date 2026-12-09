<?php

namespace Freddy\Webmail;

use DOMDocument;
use DOMElement;
use DOMNode;

/** Strict allowlist for the HTML contained in untrusted incoming mail. */
final class HtmlSanitizer
{
    private const TAGS = ['p', 'div', 'span', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'a', 'h1', 'h2', 'h3', 'h4', 'hr', 'table', 'thead', 'tbody', 'tr', 'th', 'td'];
    private const DROP_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'svg', 'math', 'video', 'audio', 'meta', 'link', 'base'];

    /**
     * Nettoie le HTML d'un message reçu par liste blanche d'éléments et d'attributs.
     *
     * Scripts, styles, formulaires, médias et images distantes sont retirés ; les liens
     * ne gardent que http(s) et mailto.
     *
     * @param string $html HTML brut du message.
     * @return string HTML sûr à insérer dans la page.
     * @see https://cheatsheetseries.owasp.org/cheatsheets/Cross_Site_Scripting_Prevention_Cheat_Sheet.html
     */
    public static function clean(string $html): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8"><div id="mail-root">' . $html . '</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $root = $document->getElementById('mail-root');
            if (!$root) {
                return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            foreach (iterator_to_array($root->childNodes) as $child) {
                self::filter($child);
            }
            $result = '';
            foreach ($root->childNodes as $child) {
                $result .= $document->saveHTML($child);
            }
            return $result;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function filter(DOMNode $node): void
    {
        if ($node instanceof DOMElement) {
            $tag = strtolower($node->tagName);
            if (in_array($tag, self::DROP_CONTENT, true)) {
                $node->parentNode?->removeChild($node);
                return;
            }
            $href = $tag === 'a' ? $node->getAttribute('href') : '';
            foreach (iterator_to_array($node->attributes) as $attribute) {
                $node->removeAttributeNode($attribute);
            }
            foreach (iterator_to_array($node->childNodes) as $child) {
                self::filter($child);
            }
            if (!in_array($tag, self::TAGS, true)) {
                while ($node->firstChild) {
                    $node->parentNode?->insertBefore($node->firstChild, $node);
                }
                $node->parentNode?->removeChild($node);
                return;
            }
            if ($tag === 'a') {
                if (self::safeUrl($href)) {
                    $node->setAttribute('href', $href);
                    $node->setAttribute('rel', 'noopener noreferrer');
                    $node->setAttribute('target', '_blank');
                }
            }
        } elseif ($node->nodeType !== XML_TEXT_NODE) {
            $node->parentNode?->removeChild($node);
        }
    }

    private static function safeUrl(string $url): bool
    {
        $url = trim($url);
        return $url !== '' && !preg_match('/[\x00-\x20\x7f]/', $url)
            && preg_match('/^(https?:\/\/|mailto:)/i', $url) === 1;
    }
}
