<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class Djebel_Plugin_Cache_Test extends TestCase
{
    private $original_server = [];
    private $original_options = [];
    private $hook_calls = [];
    private $hook_returns = null;
    private $php_errors = [];

    protected function setUp(): void
    {
        $this->original_server = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        unset($_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE']);

        $options_obj = Dj_App_Options::getInstance();
        $this->original_options = $options_obj->getAll();

        $req_obj = Dj_App_Request::getInstance();
        $req_obj->clearHeaders();
        $req_obj->clearContent();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->original_server;

        $options_obj = Dj_App_Options::getInstance();
        $options_obj->setData($this->original_options);

        $req_obj = Dj_App_Request::getInstance();
        $req_obj->clearHeaders();
        $req_obj->clearContent();
    }

    /**
     * Pins that the tag follows the page itself: the same page has the same tag, and any change in
     * it, whatever made it, has another.
     */
    public function testHandleHttpCacheTagsTheFinishedPage()
    {
        $cache_obj = Djebel_Plugin_Cache::getInstance();
        $req_obj = Dj_App_Request::getInstance();

        $req_obj->setContent('<p>Здравей, свят</p>');
        $cache_obj->handleHttpCache();
        $headers = $req_obj->getHeaders();
        $first_etag = $headers['ETag'];

        $this->assertMatchesRegularExpression('/^"[\da-f]{16}"$/', $first_etag);

        $req_obj->clearHeaders();
        $cache_obj->handleHttpCache();
        $headers = $req_obj->getHeaders();

        $this->assertSame($first_etag, $headers['ETag']);

        $req_obj->clearHeaders();
        $req_obj->setContent('<p>Здравей, свят!</p>');
        $cache_obj->handleHttpCache();
        $headers = $req_obj->getHeaders();

        $this->assertNotSame($first_etag, $headers['ETag']);
    }

    /**
     * Pins that a browser holding another version gets the full page, also when its date matches:
     * a new theme changes the page and leaves the date of its text as it was.
     */
    public function testHandleHttpCacheSendsAChangedPage()
    {
        $cache_obj = Djebel_Plugin_Cache::getInstance();
        $req_obj = Dj_App_Request::getInstance();
        $page = '<p>the new page</p>';
        $file_time = filemtime(__FILE__);
        $file_date = gmdate('D, d M Y H:i:s', $file_time) . ' GMT';

        $page_ctx = [ 'file' => __FILE__, ];

        $client_headers = [
            [ 'HTTP_IF_NONE_MATCH' => '"0000000000000000"', 'HTTP_IF_MODIFIED_SINCE' => $file_date, ],
            [ 'HTTP_IF_MODIFIED_SINCE' => $file_date, ],
            [],
        ];

        foreach ($client_headers as $client_header) {
            unset($_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE']);
            $_SERVER = array_merge($_SERVER, $client_header);

            // Each round is a visit of its own: the Cache-Control of the one before would stop the plugin
            $req_obj->clearHeaders();
            $req_obj->setContent($page);

            $cache_obj->setLastModified($page_ctx);
            $cache_obj->handleHttpCache();

            $response_code = $req_obj->getResponseCode();
            $content = $req_obj->getContent();
            $headers = $req_obj->getHeaders();

            $this->assertSame(200, $response_code);
            $this->assertSame($page, $content);
            $this->assertSame($file_date, $headers['Last-Modified']);
            $this->assertArrayHasKey('ETag', $headers);
        }
    }

    /**
     * In a process of its own: the request keeps a 304 once it is set.
     */
    #[RunInSeparateProcess]
    public function testHandleHttpCacheAnswers304ForAPageTheBrowserHolds()
    {
        $cache_obj = Djebel_Plugin_Cache::getInstance();
        $req_obj = Dj_App_Request::getInstance();

        $req_obj->setContent('<p>the same page</p>');
        $cache_obj->handleHttpCache();
        $headers = $req_obj->getHeaders();

        $_SERVER['HTTP_IF_NONE_MATCH'] = str_replace('"', '', $headers['ETag']);
        $_SERVER['HTTP_IF_NONE_MATCH'] = '"' . $_SERVER['HTTP_IF_NONE_MATCH'] . '-gzip"';
        $req_obj->clearHeaders();
        $cache_obj->handleHttpCache();

        $response_code = $req_obj->getResponseCode();
        $content = $req_obj->getContent();
        $second_headers = $req_obj->getHeaders();

        $this->assertSame(304, $response_code);
        $this->assertEmpty($content, 'a 304 sends no body');
        $this->assertSame($headers['ETag'], $second_headers['ETag']);
    }

    /**
     * Pins that a stricter policy survives: no-store on a page with a login must never become a copy
     * kept by the browser.
     */
    public function testHandleHttpCacheKeepsAPolicyThePageAlreadyHas()
    {
        $cache_obj = Djebel_Plugin_Cache::getInstance();
        $req_obj = Dj_App_Request::getInstance();

        $req_obj->setContent('<p>your account</p>');
        $req_obj->setHeader('cache-control', 'no-store');
        $cache_obj->handleHttpCache();
        $headers = $req_obj->getHeaders();

        $this->assertSame('no-store', $headers['cache-control']);
        $this->assertArrayNotHasKey('Cache-Control', $headers);
        $this->assertArrayNotHasKey('ETag', $headers);
    }

    /**
     * Pins that the answer to a form gets no cache header, since it can repeat what was typed, and
     * neither does a page while the plugin is switched off.
     */
    public function testNothingIsSetForAFormAnswerOrWhenSwitchedOff()
    {
        $cache_obj = Djebel_Plugin_Cache::getInstance();
        $req_obj = Dj_App_Request::getInstance();
        $req_obj->setContent('<p>Please enter your email</p>');
        $page_ctx = [ 'file' => __FILE__, ];

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $cache_obj->setLastModified($page_ctx);
        $cache_obj->handleHttpCache();
        $headers = $req_obj->getHeaders();

        $this->assertArrayNotHasKey('ETag', $headers);
        $this->assertArrayNotHasKey('Cache-Control', $headers);
        $this->assertArrayNotHasKey('Last-Modified', $headers);

        $options_obj = Dj_App_Options::getInstance();
        $options = $options_obj->parseBuffer("[plugins]\ndjebel-cache.http_cache_enabled = 0\n");
        $options_obj->setData($options);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $cache_obj->setLastModified($page_ctx);
        $cache_obj->handleHttpCache();
        $headers = $req_obj->getHeaders();

        $this->assertArrayNotHasKey('ETag', $headers);
        $this->assertArrayNotHasKey('Last-Modified', $headers);
    }

    /**
     * The headers one visit to a page gets.
     */
    private function visitPage($server_fields = [], $page_headers = [])
    {
        $cache_obj = Djebel_Plugin_Cache::getInstance();
        $req_obj = Dj_App_Request::getInstance();
        $visit_server = $_SERVER;

        $req_obj->clearHeaders();
        $req_obj->setContent('<p>Здравей</p>');

        foreach ($page_headers as $header_name => $header_val) {
            $req_obj->setHeader($header_name, $header_val);
        }

        $_SERVER = array_merge($_SERVER, $server_fields);
        $cache_obj->handleHttpCache();
        $headers = $req_obj->getHeaders();
        $_SERVER = $visit_server;

        return $headers;
    }

    /**
     * Pins that with nothing configured a proxy may hold the page every visitor gets for a minute,
     * the browser still asks on every visit, and the proxy is told which requests to pass on: the
     * ones that may be personal and the ones whose headers change the links of the page.
     */
    public function testHandleHttpCacheLetsAProxyHoldAPublicPage()
    {
        $proxy_vary = 'Cookie, Authorization, Origin, X-Forwarded-Host, X-Forwarded-Port, X-Forwarded-Proto, X-Forwarded-Prefix';
        $headers = $this->visitPage();

        $this->assertSame('max-age=0, must-revalidate, s-maxage=60', $headers['Cache-Control']);
        $this->assertSame($proxy_vary, $headers['Vary']);
        $this->assertArrayHasKey('ETag', $headers);

        $page_headers = [ 'vary' => 'Accept-Language', ];
        $headers = $this->visitPage([], $page_headers);
        $vary_len = strlen($headers['Vary']);

        $this->assertSame($proxy_vary . ', Accept-Language', $headers['Vary'], 'what the page varies on stays');
        $this->assertLessThanOrEqual(128, $vary_len, 'nginx keeps no page with a longer list');
    }

    /**
     * Pins that a page which may be one visitor's own never becomes the copy others get: the visitor
     * sent a cookie or signed in, the page starts a cookie, or it varies for a reason no header names.
     */
    public function testHandleHttpCacheKeepsAPersonalPagePrivate()
    {
        $personal_visits = [
            'a cookie' => [ 'HTTP_COOKIE' => 'session=abc', ],
            'a token' => [ 'HTTP_AUTHORIZATION' => 'Bearer abc', ],
            'a token after a rewrite' => [ 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer abc', ],
            'a password' => [ 'PHP_AUTH_USER' => 'ana', ],
            'a password, digest' => [ 'PHP_AUTH_DIGEST' => 'username="ana"', ],
            'a sign-in the web server did' => [ 'REMOTE_USER' => 'ana', ],
            'another site' => [ 'HTTP_ORIGIN' => 'https://example.com', ],
        ];

        foreach ($personal_visits as $label => $server_fields) {
            $headers = $this->visitPage($server_fields);

            $this->assertSame('private, no-cache', $headers['Cache-Control'], $label);
            $this->assertArrayHasKey('ETag', $headers, $label);
        }

        $personal_pages = [
            'the page starts a cookie' => [ 'Set-Cookie' => 'session=abc', ],
            'the page varies on anything' => [ 'Vary' => '*', ],
        ];

        foreach ($personal_pages as $label => $page_headers) {
            $headers = $this->visitPage([], $page_headers);

            $this->assertSame('private, no-cache', $headers['Cache-Control'], $label);
        }
    }

    /**
     * Pins how a site sets the seconds in its config: its number counts, and 0 or anything that is
     * not a number of seconds means that no proxy holds a page.
     */
    public function testGetOptionsReadsTheSitesSeconds()
    {
        $cache_obj = Djebel_Plugin_Cache::getInstance();
        $options_obj = Dj_App_Options::getInstance();

        $configured_vals = [
            '300' => 300,
            '0' => 0,
            '-5' => 0,
            'off' => 0,
            '' => 0,
        ];

        foreach ($configured_vals as $configured_val => $expected_ttl) {
            $site_options = $options_obj->parseBuffer("[plugins]\ndjebel-cache.proxy_ttl = {$configured_val}\n");
            $options_obj->setData($site_options);
            $options = $cache_obj->getOptions();

            $this->assertSame($expected_ttl, $options['proxy_ttl'], "proxy_ttl = {$configured_val}");
            $this->assertTrue($options['http_cache_enabled']);
        }

        $headers = $this->visitPage();

        $this->assertSame('private, no-cache', $headers['Cache-Control'], '0 seconds');
        $this->assertArrayNotHasKey('Vary', $headers);
    }

    /**
     * Pins the one filter over all the options: it is given every one of them, may return only those
     * it changes, and what it returns is checked like a line in the config. A listener that returns no
     * options changes nothing.
     */
    public function testGetOptionsLetsOneFilterDecide()
    {
        $cache_obj = Djebel_Plugin_Cache::getInstance();
        $default_options = [ 'http_cache_enabled' => true, 'proxy_ttl' => 60, ];

        $filter_cases = [
            [ 'returns' => [ 'proxy_ttl' => 300, ], 'expects' => [ 'http_cache_enabled' => true, 'proxy_ttl' => 300, ], ],
            [ 'returns' => [ 'http_cache_enabled' => 0, 'proxy_ttl' => '10', ], 'expects' => [ 'http_cache_enabled' => false, 'proxy_ttl' => 10, ], ],
            [ 'returns' => [ 'proxy_ttl' => 'soon', ], 'expects' => [ 'http_cache_enabled' => true, 'proxy_ttl' => 0, ], ],
            [ 'returns' => null, 'expects' => $default_options, ],
        ];

        Dj_App_Hooks::addFilter('app.plugin.cache.options', [$this, 'recordHook']);

        try {
            $results = [];

            foreach ($filter_cases as $filter_case) {
                $this->hook_returns = $filter_case['returns'];
                $results[] = $cache_obj->getOptions();
            }
        } finally {
            $is_filter_removed = Dj_App_Hooks::removeFilter('app.plugin.cache.options', [$this, 'recordHook']);
        }

        $expected_results = array_column($filter_cases, 'expects');

        $this->assertTrue($is_filter_removed, 'the listener came off');
        $this->assertSame($default_options, $this->hook_calls[0]['val']);
        $this->assertSame($expected_results, $results);
    }

    /**
     * The listener of the hook tests: it keeps what it was given and returns what the test put there.
     */
    public function recordHook($cur_val, $ctx = [])
    {
        $this->hook_calls[] = [ 'val' => $cur_val, 'ctx' => $ctx, ];

        return $this->hook_returns;
    }

    /**
     * One visit with the listener on one filter.
     *
     * @param array $params filter, returns, server_fields (optional), page_headers (optional)
     * @return Dj_App_Result success once the listener came off; headers: what the visit got,
     *         hook_calls: what the listener was given, each call with its val and ctx
     */
    private function visitWithFilter($params)
    {
        $res_obj = new Dj_App_Result();
        $server_fields = empty($params['server_fields']) ? [] : $params['server_fields'];
        $page_headers = empty($params['page_headers']) ? [] : $params['page_headers'];
        $this->hook_calls = [];
        $this->hook_returns = $params['returns'];
        Dj_App_Hooks::addFilter($params['filter'], [$this, 'recordHook']);

        try {
            $res_obj->headers = $this->visitPage($server_fields, $page_headers);
        } finally {
            $is_filter_removed = Dj_App_Hooks::removeFilter($params['filter'], [$this, 'recordHook']);
        }

        $res_obj->hook_calls = $this->hook_calls;
        $res_obj->status($is_filter_removed);

        return $res_obj;
    }

    /**
     * Pins that another plugin can change each decision: whether a page is cached at all, and whether
     * one copy may serve everybody, in both directions.
     */
    public function testEachDecisionCanBeFiltered()
    {
        $visit_params = [ 'filter' => 'app.plugin.cache.is_cacheable', 'returns' => false, ];
        $visit_res_obj = $this->visitWithFilter($visit_params);

        $this->assertTrue($visit_res_obj->isSuccess());
        $this->assertArrayNotHasKey('Cache-Control', $visit_res_obj->headers, 'not cacheable');
        $this->assertArrayHasKey('proxy_ttl', $visit_res_obj->hook_calls[0]['ctx']['options']);

        $visit_params = [ 'filter' => 'app.plugin.cache.is_shareable', 'returns' => false, ];
        $visit_res_obj = $this->visitWithFilter($visit_params);

        $this->assertTrue($visit_res_obj->isSuccess());
        $this->assertSame('private, no-cache', $visit_res_obj->headers['Cache-Control'], 'not shareable');

        $visit_params = [
            'filter' => 'app.plugin.cache.is_shareable',
            'returns' => true,
            'server_fields' => [ 'HTTP_COOKIE' => '_ga=1', 'REMOTE_USER' => 'ana', ],
        ];

        $visit_res_obj = $this->visitWithFilter($visit_params);
        $hook_call = $visit_res_obj->hook_calls[0];

        $this->assertTrue($visit_res_obj->isSuccess());
        $this->assertStringContainsString('s-maxage=60', $visit_res_obj->headers['Cache-Control'], 'the listener decides');
        $this->assertFalse($hook_call['val'], 'the plugin itself would not share it');
        $this->assertSame([ 'HTTP_COOKIE', 'REMOTE_USER', ], $hook_call['ctx']['personal_fields'], 'every reason is named');
    }

    /**
     * Pins that no listener can make the answer to a submitted form cacheable: the filter is not even
     * asked.
     */
    public function testNoFilterCanCacheTheAnswerToAForm()
    {
        $visit_params = [
            'filter' => 'app.plugin.cache.is_cacheable',
            'returns' => true,
            'server_fields' => [ 'REQUEST_METHOD' => 'POST', ],
        ];

        $visit_res_obj = $this->visitWithFilter($visit_params);

        $this->assertTrue($visit_res_obj->isSuccess());
        $this->assertEmpty($visit_res_obj->hook_calls, 'the filter did not run');
        $this->assertArrayNotHasKey('Cache-Control', $visit_res_obj->headers);
        $this->assertArrayNotHasKey('ETag', $visit_res_obj->headers);
    }

    /**
     * Pins that a listener that shares everything still can't share a page that starts a cookie, or
     * one that varies for a reason no header names: the next visitor would get this visitor's session.
     */
    public function testNoFilterCanShareAPageThatStartsACookie()
    {
        $personal_pages = [
            'the page starts a cookie' => [ 'Set-Cookie' => 'session=abc', ],
            'the page varies on anything' => [ 'Vary' => '*', ],
        ];

        foreach ($personal_pages as $label => $page_headers) {
            $visit_params = [
                'filter' => 'app.plugin.cache.is_shareable',
                'returns' => true,
                'page_headers' => $page_headers,
            ];

            $visit_res_obj = $this->visitWithFilter($visit_params);

            $this->assertTrue($visit_res_obj->isSuccess(), $label);
            $this->assertNotEmpty($visit_res_obj->hook_calls, $label);
            $this->assertSame('private, no-cache', $visit_res_obj->headers['Cache-Control'], $label);
        }
    }

    /**
     * Pins the filter over the headers: the listener sees them with the page and the decision behind
     * them, what it returns is what goes out, and an empty array sends none.
     */
    public function testTheHeadersCanBeFiltered()
    {
        $visit_params = [
            'filter' => 'app.plugin.cache.headers',
            'returns' => [ 'ETag' => '"mine"', 'Cache-Control' => 'private', 'X-Mine' => 1, ],
        ];

        $visit_res_obj = $this->visitWithFilter($visit_params);
        $headers = $visit_res_obj->headers;
        $hook_call = $visit_res_obj->hook_calls[0];
        $given_names = array_keys($hook_call['val']);

        $this->assertTrue($visit_res_obj->isSuccess());
        $this->assertSame('"mine"', $headers['ETag']);
        $this->assertSame('private', $headers['Cache-Control']);
        $this->assertSame('1', $headers['X-Mine'], 'a header the listener adds');
        $this->assertArrayNotHasKey('Vary', $headers);
        $this->assertSame([ 'ETag', 'Cache-Control', 'Vary', ], $given_names);
        $this->assertSame('<p>Здравей</p>', $hook_call['ctx']['content']);
        $this->assertTrue($hook_call['ctx']['is_shareable']);

        $visit_params['returns'] = [];
        $visit_res_obj = $this->visitWithFilter($visit_params);

        $this->assertTrue($visit_res_obj->isSuccess());
        $this->assertArrayNotHasKey('ETag', $visit_res_obj->headers);
        $this->assertArrayNotHasKey('Cache-Control', $visit_res_obj->headers);
    }

    /**
     * Pins that a listener that forgets its return, or returns something that is no header, neither
     * stops the page nor takes the private off it: a proxy could then hand this visitor's page to the
     * next one.
     */
    public function testAWrongAnswerFromAListenerKeepsAPersonalPagePrivate()
    {
        $wrong_answers = [
            [ 'filter' => 'app.plugin.cache.headers', 'returns' => null, ],
            [ 'filter' => 'app.plugin.cache.headers', 'returns' => 'public', ],
            [ 'filter' => 'app.plugin.cache.headers', 'returns' => [ 'Cache-Control' => null, ], ],
            [ 'filter' => 'app.plugin.cache.headers', 'returns' => [ 'Cache-Control' => [ 'public', ], 'X-Mine' => [], ], ],
            [ 'filter' => 'app.plugin.cache.is_cacheable', 'returns' => null, ],
            [ 'filter' => 'app.plugin.cache.is_shareable', 'returns' => null, ],
            [ 'filter' => 'app.plugin.cache.options', 'returns' => null, ],
        ];

        foreach ($wrong_answers as $visit_params) {
            $label = json_encode($visit_params);
            $visit_params['server_fields'] = [ 'HTTP_COOKIE' => 'session=abc', ];
            $visit_res_obj = $this->visitWithFilter($visit_params);

            $this->assertTrue($visit_res_obj->isSuccess(), $label);
            $this->assertNotEmpty($visit_res_obj->hook_calls, $label);
            $this->assertSame('private, no-cache', $visit_res_obj->headers['Cache-Control'], $label);
            $this->assertArrayNotHasKey('X-Mine', $visit_res_obj->headers, $label);
        }
    }

    /**
     * Pins the filter over what the tag is made from: two visits whose pages differ only in a part the
     * listener takes out have one tag, and the visitor still gets the page as it is. A listener that
     * returns no text leaves the tag to the page, since one tag for every page would hide each change.
     */
    public function testWhatTheTagIsMadeFromCanBeFiltered()
    {
        $req_obj = Dj_App_Request::getInstance();
        $plain_headers = $this->visitPage();

        $visit_params = [ 'filter' => 'app.plugin.cache.tag_content', 'returns' => '<p>no clock</p>', ];
        $first_res_obj = $this->visitWithFilter($visit_params);
        $content = $req_obj->getContent();

        $this->assertTrue($first_res_obj->isSuccess());
        $this->assertSame('<p>Здравей</p>', $first_res_obj->hook_calls[0]['val'], 'the listener gets the page');
        $this->assertSame('<p>Здравей</p>', $content, 'the visitor gets it unchanged');
        $this->assertNotSame($plain_headers['ETag'], $first_res_obj->headers['ETag']);

        $second_res_obj = $this->visitWithFilter($visit_params);

        $this->assertTrue($second_res_obj->isSuccess());
        $this->assertSame($first_res_obj->headers['ETag'], $second_res_obj->headers['ETag']);

        $no_texts = [ '', null, true, [ 'a', ], ];

        foreach ($no_texts as $no_text) {
            $visit_params['returns'] = $no_text;
            $visit_res_obj = $this->visitWithFilter($visit_params);
            $label = json_encode($no_text);

            $this->assertTrue($visit_res_obj->isSuccess(), $label);
            $this->assertSame($plain_headers['ETag'], $visit_res_obj->headers['ETag'], $label);
        }
    }

    /**
     * Keeps what PHP complains about: the test run itself leaves deprecations out.
     */
    public function recordPHPError($level, $msg)
    {
        $this->php_errors[] = $msg;

        return true;
    }

    /**
     * Pins the filter over the date: a listener's time is the one sent, also with a fraction of a
     * second, and a value that is no time sends none. PHP has nothing to complain about in any of them.
     */
    public function testTheDateCanBeFiltered()
    {
        $cache_obj = Djebel_Plugin_Cache::getInstance();
        $req_obj = Dj_App_Request::getInstance();
        $page_ctx = [ 'last_modified' => '2024-01-05 10:00:00 GMT', ];
        $returned_times = [ 1718877600, 1718877600.5, 'yesterday', 0, ];
        $sent_dates = [];

        Dj_App_Hooks::addFilter('app.plugin.cache.last_modified', [$this, 'recordHook']);
        set_error_handler([$this, 'recordPHPError']);

        try {
            foreach ($returned_times as $returned_time) {
                $this->hook_returns = $returned_time;
                $req_obj->clearHeaders();
                $cache_obj->setLastModified($page_ctx);
                $headers = $req_obj->getHeaders();
                $sent_dates[] = empty($headers['Last-Modified']) ? '' : $headers['Last-Modified'];
            }
        } finally {
            restore_error_handler();
            $is_filter_removed = Dj_App_Hooks::removeFilter('app.plugin.cache.last_modified', [$this, 'recordHook']);
        }

        $this->assertTrue($is_filter_removed, 'the listener came off');
        $this->assertEmpty($this->php_errors);
        $this->assertSame([ 'Thu, 20 Jun 2024 10:00:00 GMT', 'Thu, 20 Jun 2024 10:00:00 GMT', '', '', ], $sent_dates);
        $this->assertSame(1704448800, $this->hook_calls[0]['val'], "the plugin's own time");
        $this->assertSame([ $page_ctx, ], $this->hook_calls[0]['ctx']['content_recs']);
    }

    /**
     * The listener of the action test.
     */
    public function recordAction($ctx = [])
    {
        $this->hook_calls[] = $ctx;
    }

    /**
     * Pins the action after the work: a listener, such as one that counts how often a page was sent
     * again, learns the headers and whether the answer was a 304. In a process of its own, since the
     * request keeps a 304 once it is set.
     */
    #[RunInSeparateProcess]
    public function testTheHandledPageIsAnnounced()
    {
        Dj_App_Hooks::addAction('app.plugin.cache.page_handled', [$this, 'recordAction']);

        $first_headers = $this->visitPage();
        $holder_fields = [ 'HTTP_IF_NONE_MATCH' => $first_headers['ETag'], ];
        $second_headers = $this->visitPage($holder_fields);

        $is_action_removed = Dj_App_Hooks::removeAction('app.plugin.cache.page_handled', [$this, 'recordAction']);

        $this->assertTrue($is_action_removed, 'the listener came off');
        $this->assertCount(2, $this->hook_calls);
        $this->assertFalse($this->hook_calls[0]['is_not_modified'], 'the first visit gets the page');
        $this->assertTrue($this->hook_calls[1]['is_not_modified'], 'the second one holds it');
        $this->assertSame($first_headers['ETag'], $this->hook_calls[0]['headers']['ETag']);
        $this->assertSame($first_headers['ETag'], $second_headers['ETag']);
    }

    /**
     * Pins that the newest date wins wherever it is: a post in the middle of a list, or a file edited
     * after the date its text gives. A date still to come is never sent.
     */
    public function testSetLastModifiedTakesTheNewestDate()
    {
        $cache_obj = Djebel_Plugin_Cache::getInstance();
        $req_obj = Dj_App_Request::getInstance();

        $list_ctx = [
            'files' => [
                [ 'last_modified' => '2024-01-05 10:00:00 GMT', ],
                [ 'last_modified' => '2024-06-20 10:00:00 GMT', ],
                [ 'last_modified' => '', 'file' => __DIR__ . '/no_such_post.md', ],
                [ 'last_modified' => '2024-03-01 10:00:00 GMT', ],
            ],
        ];

        $cache_obj->setLastModified($list_ctx);
        $headers = $req_obj->getHeaders();

        $this->assertSame('Thu, 20 Jun 2024 10:00:00 GMT', $headers['Last-Modified']);

        $post_ctx = [
            'file' => __FILE__,
            'last_modified' => '2024-01-05 10:00:00 GMT',
        ];

        $cache_obj->setLastModified($post_ctx);
        $headers = $req_obj->getHeaders();
        $sent_time = strtotime($headers['Last-Modified']);
        $file_time = filemtime(__FILE__);

        $this->assertSame($file_time, $sent_time);

        $future_ctx = [ 'last_modified' => '2999-01-01', ];
        $cache_obj->setLastModified($future_ctx);
        $headers = $req_obj->getHeaders();
        $sent_time = strtotime($headers['Last-Modified']);
        $now = time();

        $this->assertLessThanOrEqual($now, $sent_time);

        $req_obj->clearHeaders();
        $cache_obj->setLastModified();
        $headers = $req_obj->getHeaders();

        $this->assertArrayNotHasKey('Last-Modified', $headers, 'content with no date sends none');
    }
}
