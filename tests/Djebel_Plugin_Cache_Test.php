<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class Djebel_Plugin_Cache_Test extends TestCase
{
    private $original_server = [];
    private $original_options = [];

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
        $this->assertSame('private, no-cache', $headers['Cache-Control']);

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
