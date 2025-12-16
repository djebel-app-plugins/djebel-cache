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

/**
 * HTTP caching plugin for Djebel framework
 * Handles ETag generation, Last-Modified headers, and 304 Not Modified responses
 */
class Djebel_Plugin_Cache
{
    private $plugin_id = 'djebel-cache';

    /**
     * Handle HTTP cache headers for static content
     * Generates ETag from file path + mtime, checks conditional headers, sends 304 if not modified
     *
     * @param array $ctx Context with 'file' key
     * @return void
     */
    public function handleHttpCache($ctx = [])
    {
        $file = empty($ctx['file']) ? '' : $ctx['file'];

        if (empty($file)) {
            return;
        }

        if (!file_exists($file)) {
            return;
        }

        $options_obj = Dj_App_Options::getInstance();
        $is_disabled = $options_obj->isDisabled('plugins.djebel-cache.http_cache_enabled');

        if ($is_disabled) {
            return;
        }

        $file_mtime = filemtime($file);

        if (empty($file_mtime)) {
            return;
        }

        $etag_input = $file . ':' . $file_mtime;
        $etag = Dj_App_Util::generateHash($etag_input, 16);
        $last_modified = gmdate('D, d M Y H:i:s', $file_mtime) . ' GMT';

        $cache_params = [
            'etag' => $etag,
            'last_modified' => $last_modified,
        ];

        $this->applyHttpCacheHeaders($cache_params);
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
