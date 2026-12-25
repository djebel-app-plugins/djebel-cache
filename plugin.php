<?php
/*
dj_plugin_name: Djebel Cache
dj_plugin_uri: https://djebel.com/plugins/djebel-cache
dj_description: HTTP caching with ETag and Last-Modified headers, 304 Not Modified support
dj_version: 1.0.0
dj_load_priority: 10
dj_tags: cache, etag, http, performance
dj_stable_version: 1.0.0
dj_min_php_ver: 7.4
dj_min_dj_app_ver: 1.0.0
dj_tested_with_dj_app_ver: 1.0.0
dj_author_name: Svetoslav Marinov (Slavi)
dj_company_name: Orbisius
dj_author_uri: https://orbisius.com
dj_text_domain: djebel-cache
dj_license: gpl2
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
 * sent twice. A proxy or a CDN in front of the site may answer with a page it holds for a short
 * while, so most visits never reach PHP.
 */
class Djebel_Plugin_Cache
{
    /**
     * Keep the copy, but ask before each use; private keeps it out of shared caches.
     */
    const CACHE_CONTROL = 'private, no-cache';

    /**
     * How many seconds a proxy may answer with a page it holds. A change shows once they pass.
     */
    const PROXY_TTL = 60;

    /**
     * A proxy finds a page by its address alone. Naming these makes it pass on a request that carries
     * one of them, so a visitor who has just signed in is never given the signed-out page. The
     * forwarded ones change the links of the page, and any visitor can send them, so a page made for
     * such a request is never given to the next visitor. nginx keeps no page at all when the list is
     * longer than 128 characters, and a page may add names of its own.
     */
    const PROXY_VARY = 'Cookie, Authorization, Origin, X-Forwarded-Host, X-Forwarded-Port, X-Forwarded-Proto, X-Forwarded-Prefix';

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

        $last_modified_ctx = [ 'content_recs' => $content_recs, ];
        $newest_time = Dj_App_Hooks::applyFilter('app.plugin.cache.last_modified', $newest_time, $last_modified_ctx);

        if (empty($newest_time) || !is_numeric($newest_time)) {
            return;
        }

        // A listener may return microtime(true), and the header has whole seconds
        $newest_time = (int) $newest_time;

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

        // The lines PHP already holds, the way a session start adds them, and the ones still waiting
        $header_lines = headers_list();
        $headers = $req_obj->getHeaders();

        foreach ($headers as $header_name => $header_val) {
            $header_lines[] = $header_name . ': ' . $header_val;
        }

        $is_shareable = $this->isShareable();
        $vary_vals = [ self::PROXY_VARY, ];

        foreach ($header_lines as $header_line) {
            // Whoever chose a policy for this page keeps it, such as no-store on a page with a login
            if (stripos($header_line, 'cache-control:') === 0) {
                return;
            }

            if (stripos($header_line, 'set-cookie:') === 0) {
                $is_shareable = false;
            } elseif (stripos($header_line, 'vary:') === 0) {
                $vary_val = substr($header_line, 5);
                $vary_vals[] = Dj_App_String_Util::trim($vary_val);
            }
        }

        $vary = implode(', ', $vary_vals);

        // * says the page differs for reasons no header names, so no two visitors may share it
        if (strpos($vary, '*') !== false) {
            $is_shareable = false;
        }

        $options = $this->getOptions();

        // A part that differs on every visit, such as a clock or a form token, makes every page look
        // changed. The filter takes such a part out of the tag, never out of the page
        $tag_content = Dj_App_Hooks::applyFilter('app.plugin.cache.tag_content', $content);

        // A listener that returns true for every page would give them all one tag, and a browser would
        // never see a change again
        if (empty($tag_content) || !is_string($tag_content)) {
            $tag_content = $content;
        }

        $etag = Dj_App_Util::generateHash($tag_content, 16);
        $cache_headers = [ 'ETag' => '"' . $etag . '"', ];

        // max-age is the browser's, which asks on every visit, and s-maxage the proxy's
        if ($is_shareable && $options['proxy_ttl'] > 0) {
            $cache_headers['Cache-Control'] = 'max-age=0, must-revalidate, s-maxage=' . $options['proxy_ttl'];
            $cache_headers['Vary'] = $vary;
        } else {
            $cache_headers['Cache-Control'] = self::CACHE_CONTROL;
        }

        $headers_ctx = [
            'content' => $content,
            'options' => $options,
            'is_shareable' => $is_shareable,
        ];

        $filtered_headers = Dj_App_Hooks::applyFilter('app.plugin.cache.headers', $cache_headers, $headers_ctx);

        // Where a listener returns no text, the header made here stays: without its "private" a proxy
        // could hand one visitor's page to the next
        if (is_array($filtered_headers)) {
            $own_headers = array_intersect_key($cache_headers, $filtered_headers);
            $text_headers = array_filter($filtered_headers, 'is_scalar');
            $cache_headers = array_merge($own_headers, $text_headers);
        }

        // A listener that wants none of them returns an empty array
        if (empty($cache_headers)) {
            return;
        }

        foreach ($cache_headers as $header_name => $header_val) {
            $req_obj->setHeader($header_name, $header_val);
        }

        // The date is left out on purpose: it is the content's alone, so a browser that sends only a
        // date gets the full page rather than one with an old theme
        $etag = empty($cache_headers['ETag']) ? '' : $cache_headers['ETag'];
        $copy_params = [
            'etag' => $etag,
        ];

        $is_not_modified = $req_obj->isClientCopyCurrent($copy_params);

        if ($is_not_modified) {
            $req_obj->setResponseCode(304);
            $req_obj->clearContent();
        }

        $handled_ctx = [
            'headers' => $cache_headers,
            'is_not_modified' => $is_not_modified,
        ];

        Dj_App_Hooks::doAction('app.plugin.cache.page_handled', $handled_ctx);
    }

    /**
     * Whether this answer may be kept at all: the plugin is on and the page was asked for, not sent
     * a form. The answer to a form can repeat what the visitor typed, so no filter can turn that one
     * on.
     *
     * @return bool
     */
    public function isCacheable()
    {
        $req_obj = Dj_App_Request::getInstance();

        if (!$req_obj->isGet() && !$req_obj->isHead()) {
            return false;
        }

        $options = $this->getOptions();
        $ctx = [ 'options' => $options, ];
        $is_cacheable = Dj_App_Hooks::applyFilter('app.plugin.cache.is_cacheable', $options['http_cache_enabled'], $ctx);

        // A listener that forgot its return must not take the "private" off one visitor's page
        if (is_null($is_cacheable)) {
            $is_cacheable = $options['http_cache_enabled'];
        }

        return $is_cacheable;
    }

    /**
     * Whether this request gets the page every visitor gets, so one copy may serve them all. A cookie
     * or a sign-in can make the page this visitor's own, and an Origin brings headers meant for one
     * other site.
     *
     * @return bool
     */
    public function isShareable()
    {
        $personal_fields = [
            'HTTP_COOKIE',
            'HTTP_AUTHORIZATION',
            'REDIRECT_HTTP_AUTHORIZATION',
            'PHP_AUTH_USER',
            'PHP_AUTH_DIGEST',
            'REMOTE_USER',
            'HTTP_ORIGIN',
        ];

        $sent_fields = [];

        foreach ($personal_fields as $personal_field) {
            if (!empty($_SERVER[$personal_field])) {
                $sent_fields[] = $personal_field;
            }
        }

        // All of them, so a listener that lets one pass still sees the others
        $ctx = [ 'personal_fields' => $sent_fields, ];
        $is_shareable = empty($sent_fields);
        $is_shareable = Dj_App_Hooks::applyFilter('app.plugin.cache.is_shareable', $is_shareable, $ctx);

        return $is_shareable;
    }

    /**
     * The options in force: the site's [plugins] djebel-cache.* lines over the defaults, then one
     * filter over all of them, app.plugin.cache.options. One filter decides about several options at
     * once, or for a single page, and may return only the ones it changes.
     *
     * @return array http_cache_enabled (bool), proxy_ttl (int, 0 or more seconds)
     */
    public function getOptions()
    {
        $options_obj = Dj_App_Options::getInstance();
        $is_disabled = $options_obj->isDisabled('plugins.djebel-cache.http_cache_enabled');
        $proxy_ttl = $options_obj->get('plugins.djebel-cache.proxy_ttl', self::PROXY_TTL);

        $options = [
            'http_cache_enabled' => !$is_disabled,
            'proxy_ttl' => $proxy_ttl,
        ];

        $filtered_options = Dj_App_Hooks::applyFilter('app.plugin.cache.options', $options);

        if (is_array($filtered_options)) {
            $options = array_merge($options, $filtered_options);
        }

        // Read after the filter, so a value it sets is checked too. Anything but a number of seconds
        // shares nothing
        $proxy_ttl = Dj_App_Util::getField('proxy_ttl', $options, 0);
        $options['proxy_ttl'] = max($proxy_ttl, 0);
        $options['http_cache_enabled'] = Dj_App_Util::isEnabled($options['http_cache_enabled']);

        return $options;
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
