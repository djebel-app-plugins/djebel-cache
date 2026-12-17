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

Dj_App_Hooks::addAction('app.plugin.static_content.pre_load_content', [$obj, 'setLastModified']);
Dj_App_Hooks::addAction('app.plugin.static_content.post_load_post', [$obj, 'setLastModified']);
Dj_App_Hooks::addAction('app.plugin.static_content.post_load_listing', [$obj, 'setLastModified']);

// 10 is ahead of the default priority, at which the headers are sent on this same action
Dj_App_Hooks::addAction('app.page.output_http_headers', [$obj, 'handleHttpCache'], 10);

/**
 * Lets a browser keep a page and ask each time whether it is still current. An unchanged page is
 * answered with a 304 and no body, so a changed one is never missed and an unchanged one is not
 * sent twice.
 */
class Djebel_Plugin_Cache
{
    /**
     * Keep the copy, but ask before each use; private keeps it out of shared caches.
     */
    const CACHE_CONTROL = 'private, no-cache';

    /**
     * Sets Last-Modified to the newest date of the content behind the page: the time its file
     * changed, or the date the content gives itself when that is later.
     *
     * @param array $ctx file and last_modified of one page or post, or files: a list of such records
     * @return void
     */
    public function setLastModified($ctx = [])
    {
        if (!$this->isCacheable()) {
            return;
        }

        $content_recs = empty($ctx['files']) ? [ $ctx, ] : $ctx['files'];
        $newest_time = 0;

        foreach ($content_recs as $content_rec) {
            if (!empty($content_rec['last_modified'])) {
                $declared_time = Dj_App_Util::strtotime($content_rec['last_modified']);
                $newest_time = max($newest_time, $declared_time);
            }

            if (!empty($content_rec['file']) && is_file($content_rec['file'])) {
                $file_time = filemtime($content_rec['file']);
                $newest_time = max($newest_time, $file_time);
            }
        }

        if (empty($newest_time)) {
            return;
        }

        // Content can carry a date that is still to come, and a page cannot have changed in the future
        $now = time();
        $newest_time = min($newest_time, $now);
        $last_modified = gmdate('D, d M Y H:i:s', $newest_time) . ' GMT';

        $req_obj = Dj_App_Request::getInstance();
        $req_obj->setHeader('Last-Modified', $last_modified);
    }

    /**
     * Tags the finished page and turns the answer into a 304 when the browser already holds it. The
     * tag is made from the page itself, so a new theme, menu or plugin changes it like an edited
     * text does.
     *
     * @return void
     */
    public function handleHttpCache()
    {
        if (!$this->isCacheable()) {
            return;
        }

        $req_obj = Dj_App_Request::getInstance();

        if ($req_obj->getResponseCode() != 200) {
            return;
        }

        $content = $req_obj->getContent();

        if (empty($content)) {
            return;
        }

        // Whoever chose a policy for this page keeps it, such as no-store on a page with a login.
        // It is a header waiting to be sent, 'Cache-Control', or a line PHP already holds,
        // 'Cache-Control: no-store', the way a session start adds it
        $headers = $req_obj->getHeaders();
        $header_names = array_keys($headers);
        $sent_headers = headers_list();
        $header_names = array_merge($header_names, $sent_headers);

        foreach ($header_names as $header_name) {
            if (stripos($header_name, 'cache-control') === 0) {
                return;
            }
        }

        $etag = Dj_App_Util::generateHash($content, 16);
        $etag = '"' . $etag . '"';

        $req_obj->setHeader('ETag', $etag);
        $req_obj->setHeader('Cache-Control', self::CACHE_CONTROL);

        // The date is left out on purpose: it is the content's alone, so a browser that sends only a
        // date gets the full page rather than one with an old theme
        $copy_params = [
            'etag' => $etag,
        ];

        if ($req_obj->isClientCopyCurrent($copy_params)) {
            $req_obj->setResponseCode(304);
            $req_obj->clearContent();
        }
    }

    /**
     * Whether this answer may be kept at all: the plugin is on and the page was asked for, not sent
     * a form. The answer to a form can repeat what the visitor typed.
     *
     * @return bool
     */
    public function isCacheable()
    {
        $req_obj = Dj_App_Request::getInstance();

        if (!$req_obj->isGet() && !$req_obj->isHead()) {
            return false;
        }

        $options_obj = Dj_App_Options::getInstance();
        $is_disabled = $options_obj->isDisabled('plugins.djebel-cache.http_cache_enabled');
        $is_cacheable = !$is_disabled;

        return $is_cacheable;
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
