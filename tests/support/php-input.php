<?php

/**
 * A php://input with a chosen body, for tests that read the raw request body: the CLI has
 * no request, so the whole php:// wrapper is replaced until restore(). Every other php://
 * stream is unavailable meanwhile.
 *
 * This file is development-only and is excluded from plugin distribution.
 */
final class SUPCheckout_Test_Php_Input {
    /** @var string */
    public static $body = '';
    /** @var int Times php://input was opened. */
    public static $opened = 0;
    /** @var int Bytes handed out. */
    public static $read = 0;

    /** @var resource|null */
    public $context;
    /** @var int */
    private $offset = 0;

    /**
     * @param string $body Raw request body.
     * @return void
     */
    public static function set($body) {
        self::restore();
        self::$body = (string) $body;
        self::$opened = 0;
        self::$read = 0;
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', self::class);
    }

    /** @return void */
    public static function restore() {
        if (in_array('php', stream_get_wrappers(), true)) {
            @stream_wrapper_restore('php');
        }
    }

    public function stream_open($path, $mode, $options, &$opened_path) {
        if ($path !== 'php://input') {
            return false;
        }
        self::$opened++;
        return true;
    }

    public function stream_read($count) {
        $chunk = (string) substr(self::$body, $this->offset, $count);
        $this->offset += strlen($chunk);
        self::$read += strlen($chunk);
        return $chunk;
    }

    public function stream_eof() {
        return $this->offset >= strlen(self::$body);
    }

    public function stream_stat() {
        return array();
    }
}
