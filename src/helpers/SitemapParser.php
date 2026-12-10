<?php

namespace Tahadudhiya\AssetMonitor\helpers;

/**
 * Reads page and sitemap URLs from a sitemap or sitemap index. External entities and network
 * access are never followed while parsing.
 */
final class SitemapParser
{
    /**
     * @return array{urls: list<string>, sitemaps: list<string>}
     */
    public static function parse(string $xml, int $limit = 10000): array
    {
        $result = ['urls' => [], 'sitemaps' => []];

        if (trim($xml) === '' || stripos($xml, '<!ENTITY') !== false || stripos($xml, '<!DOCTYPE') !== false) {
            return $result;
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $document = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($document === false) {
            return $result;
        }

        $key = strtolower($document->getName()) === 'sitemapindex' ? 'sitemaps' : 'urls';

        foreach ($document->children() as $child) {
            foreach ($child->children() as $node) {
                if (strtolower($node->getName()) === 'loc') {
                    $url = trim((string)$node);

                    if ($url !== '' && preg_match('#^https?://#i', $url)) {
                        $result[$key][] = $url;
                    }
                }
            }

            if (count($result[$key]) >= $limit) {
                break;
            }
        }

        return $result;
    }
}
