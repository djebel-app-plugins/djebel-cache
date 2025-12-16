<?php
/*
plugin_name: Djebel Cache
plugin_uri: https://djebel.com/plugins/djebel-cache
description: HTTP caching with ETag and Last-Modified headers, 304 Not Modified support
version: 1.0.0
load_priority: 10
tags: cache, etag, http, performance
stable_version: 1.0.0
min_php_ver: 7.4
min_dj_app_ver: 1.0.0
tested_with_dj_app_ver: 1.0.0
author_name: Svetoslav Marinov (Slavi)
company_name: Orbisius
author_uri: https://orbisius.com
text_domain: djebel-cache
license: gpl2
*/

$obj = Djebel_Plugin_Cache::getInstance();

Dj_App_Hooks::addAction('app.plugin.static_content.pre_load_content', [ $obj, 'handleHttpCache', ]);
Dj_App_Hooks::addAction('app.plugin.static_content.post_load_post', [ $obj, 'handleHttpCache', ]);
Dj_App_Hooks::addAction('app.plugin.static_content.post_load_listing', [ $obj, 'handleHttpCacheFromListing', ]);

/**
 * HTTP caching plugin for Djebel framework
 * Handles ETag generation, Last-Modified headers, and 304 Not Modified responses
 */
class Djebel_Plugin_Cache
{
    private $plugin_id = 'djebel-cache';

    /**
     * Handle HTTP cache for single content
     * Uses frontmatter last_modified, falls back to file mtime
     *
     * @param array $ctx Context with 'last_modified' and/or 'file'
     * @return void
     */
    public function handleHttpCache($ctx = [])
    {
        if (!$this->isEnabled()) {
            return;
        }

        $file = empty($ctx['file']) ? '' : $ctx['file'];
        $last_modified = empty($ctx['last_modified']) ? '' : $ctx['last_modified'];

        // Try frontmatter last_modified first
        if (!empty($last_modified)) {
            $timestamp = strtotime($last_modified);

            if (!empty($timestamp)) {
                $cache_params = [
                    'etag_input' => $last_modified,
                    'timestamp' => $timestamp,
                ];

                $this->sendCacheHeaders($cache_params);
                return;
            }
        }

        // Fallback to file mtime
        if (!empty($file) && file_exists($file)) {
            $file_mtime = filemtime($file);

            if (!empty($file_mtime)) {
                $etag_input = $file . ':' . $file_mtime;

                $cache_params = [
                    'etag_input' => $etag_input,
                    'timestamp' => $file_mtime,
                ];

                $this->sendCacheHeaders($cache_params);
            }
        }
    }

    /**
     * Handle HTTP cache for listing page
     * Uses newest last_modified from first/last file + count for ETag
     *
     * @param array $ctx Context with 'files' array
     * @return void
     */
    public function handleHttpCacheFromListing($ctx = [])
    {
        if (!$this->isEnabled()) {
            return;
        }

        $files = empty($ctx['files']) ? [] : $ctx['files'];

        if (empty($files)) {
            return;
        }

        $count = count($files);

        // Check first and last file, use newest last_modified
        $first_file = reset($files);
        $last_file = end($files);

        $first_modified = empty($first_file['last_modified']) ? '' : $first_file['last_modified'];
        $last_modified = empty($last_file['last_modified']) ? '' : $last_file['last_modified'];

        $first_timestamp = empty($first_modified) ? 0 : strtotime($first_modified);
        $last_timestamp = empty($last_modified) ? 0 : strtotime($last_modified);

        // Pick newest
        $timestamp = max($first_timestamp, $last_timestamp);

        if (empty($timestamp)) {
            return;
        }

        $newest_modified = ($first_timestamp >= $last_timestamp) ? $first_modified : $last_modified;
        $etag_input = $newest_modified . ':' . $count;

        $cache_params = [
            'etag_input' => $etag_input,
            'timestamp' => $timestamp,
        ];

        $this->sendCacheHeaders($cache_params);
    }

    /**
     * Generate and send HTTP cache headers
     *
     * @param array $params with 'etag_input' and 'timestamp' keys
     * @return void
     */
    private function sendCacheHeaders($params)
    {
        $etag_input = empty($params['etag_input']) ? '' : $params['etag_input'];
        $timestamp = empty($params['timestamp']) ? 0 : (int) $params['timestamp'];

        if (empty($etag_input) || empty($timestamp)) {
            return;
        }

        $etag = Dj_App_Util::generateHash($etag_input, 16);
        $last_modified = gmdate('D, d M Y H:i:s', $timestamp) . ' GMT';

        $cache_params = [
            'etag' => $etag,
            'last_modified' => $last_modified,
        ];

        $this->applyHttpCacheHeaders($cache_params);
    }

    /**
     * Check if HTTP caching is enabled
     *
     * @return bool
     */
    private function isEnabled()
    {
        $options_obj = Dj_App_Options::getInstance();
        $is_disabled = $options_obj->isDisabled('plugins.djebel-cache.http_cache_enabled');

        $is_enabled = !$is_disabled;

        return $is_enabled;
    }

    /**
     * Check if client's cached version is still valid (for 304 Not Modified responses)
     *
     * @param array $params Cache parameters with 'etag' and 'last_modified' keys
     * @return bool True if content not modified (should send 304), false otherwise
     */
    private function isContentNotModified($params)
    {
        $params_filtered = array_filter($params);

        if (empty($params_filtered)) {
            return false;
        }

        $etag = empty($params['etag']) ? '' : $params['etag'];
        $last_modified = empty($params['last_modified']) ? '' : $params['last_modified'];

        // Check If-None-Match header (ETag comparison) - takes precedence per RFC 7232
        $if_none_match = empty($_SERVER['HTTP_IF_NONE_MATCH']) ? '' : $_SERVER['HTTP_IF_NONE_MATCH'];

        if (!empty($if_none_match) && !empty($etag)) {
            $if_none_match_clean = trim($if_none_match, '"');
            $etag_clean = trim($etag, '"');

            if ($if_none_match_clean === $etag_clean) {
                return true;
            }
        }

        // Check If-Modified-Since header (timestamp comparison)
        $if_modified_since = empty($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? '' : $_SERVER['HTTP_IF_MODIFIED_SINCE'];

        if (!empty($if_modified_since) && !empty($last_modified)) {
            $if_modified_timestamp = strtotime($if_modified_since);

            if (empty($if_modified_timestamp)) {
                return false;
            }

            $last_modified_timestamp = strtotime($last_modified);

            if (empty($last_modified_timestamp)) {
                return false;
            }

            if ($last_modified_timestamp <= $if_modified_timestamp) {
                return true;
            }
        }

        return false;
    }

    /**
     * Apply HTTP cache headers and handle 304 responses
     *
     * @param array $params Cache parameters with 'etag' and 'last_modified' keys
     * @return void
     */
    private function applyHttpCacheHeaders($params)
    {
        $req_obj = Dj_App_Request::getInstance();
        $etag = empty($params['etag']) ? '' : $params['etag'];
        $last_modified = empty($params['last_modified']) ? '' : $params['last_modified'];

        if ($this->isContentNotModified($params)) {
            if (!empty($etag)) {
                $etag_header = sprintf('"%s"', $etag);
                $req_obj->setHeader('ETag', $etag_header);
            }

            if (!empty($last_modified)) {
                $req_obj->setHeader('Last-Modified', $last_modified);
            }

            $req_obj->setResponseCode(304);
            $req_obj->outputHeaders();
            Dj_App::exit();
        }

        if (!empty($etag)) {
            $etag_header = sprintf('"%s"', $etag);
            $req_obj->setHeader('ETag', $etag_header);
        }

        if (!empty($last_modified)) {
            $req_obj->setHeader('Last-Modified', $last_modified);
        }

        // Enable browser caching (1 hour default)
        $req_obj->setHeader('Cache-Control', 'public, max-age=3600');
    }

    /**
     * Singleton pattern
     *
     * @return static
     */
    public static function getInstance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new static();
        }

        return $instance;
    }
}
