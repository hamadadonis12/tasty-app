<?php

declare(strict_types=1);

namespace App\Infrastructure\Kafka;

use Closure;
use FFI;
use FFI\CData;
use Throwable;

/**
 * librdkafka, the standard Kafka client library, bound by FFI.
 *
 * The same approach the API takes for H3: no PHP extension to compile, only
 * the system library (Debian package librdkafka1) and ffi.enable. Only the
 * calls the producer and consumer use are declared. Delivery reports are
 * read from the event queue rather than through a callback, so no PHP code
 * runs inside the library.
 *
 * An instance forwards each call to the library; the signatures below are
 * what it accepts.
 *
 * @method string rd_kafka_err2str(int $err)
 * @method int rd_kafka_last_error()
 * @method CData rd_kafka_conf_new()
 * @method int rd_kafka_conf_set(CData $conf, string $name, string $value, CData $errstr, int $size)
 * @method void rd_kafka_conf_set_events(CData $conf, int $events)
 * @method void rd_kafka_conf_destroy(CData $conf)
 * @method CData|null rd_kafka_new(int $type, CData $conf, CData $errstr, int $size)
 * @method void rd_kafka_destroy(CData $rk)
 * @method CData|null rd_kafka_topic_new(CData $rk, string $topic, null $conf)
 * @method void rd_kafka_topic_destroy(CData $rkt)
 * @method int rd_kafka_produce(CData $rkt, int $partition, int $flags, string $payload, int $len, string $key, int $keylen, null $opaque)
 * @method int rd_kafka_flush(CData $rk, int $timeoutMs)
 * @method CData rd_kafka_queue_get_main(CData $rk)
 * @method void rd_kafka_queue_destroy(CData $queue)
 * @method CData|null rd_kafka_queue_poll(CData $queue, int $timeoutMs)
 * @method int rd_kafka_event_type(CData $event)
 * @method CData|null rd_kafka_event_message_next(CData $event)
 * @method string rd_kafka_event_error_string(CData $event)
 * @method int rd_kafka_event_error_is_fatal(CData $event)
 * @method void rd_kafka_event_destroy(CData $event)
 * @method int rd_kafka_poll_set_consumer(CData $rk)
 * @method CData rd_kafka_topic_partition_list_new(int $size)
 * @method mixed rd_kafka_topic_partition_list_add(CData $list, string $topic, int $partition)
 * @method void rd_kafka_topic_partition_list_destroy(CData $list)
 * @method int rd_kafka_subscribe(CData $rk, CData $topics)
 * @method CData|null rd_kafka_consumer_poll(CData $rk, int $timeoutMs)
 * @method int rd_kafka_commit_message(CData $rk, CData $message, int $async)
 * @method int rd_kafka_consumer_close(CData $rk)
 * @method void rd_kafka_message_destroy(CData $message)
 * @method CData|null rd_kafka_produceva(CData $rk, CData $vus, int $count)
 * @method int rd_kafka_error_code(CData $error)
 * @method string rd_kafka_error_string(CData $error)
 * @method void rd_kafka_error_destroy(CData $error)
 * @method int rd_kafka_message_headers(CData $message, CData $headers)
 * @method int rd_kafka_header_get_all(CData $headers, int $index, CData $name, CData $value, CData $size)
 */
final class Librdkafka
{
    public const PRODUCER = 0;

    public const CONSUMER = 1;

    public const PARTITION_UNASSIGNED = -1;

    public const MSG_F_COPY = 0x2;

    public const EVENT_DR = 0x1;

    public const EVENT_ERROR = 0x8;

    public const ERR_QUEUE_FULL = -184;

    public const ERR_PARTITION_EOF = -191;

    public const ERR_TIMED_OUT = -185;

    public const ERR_NOENT = -156;

    /** rd_kafka_vtype_t, the field kinds rd_kafka_produceva() takes. */
    private const VTYPE_TOPIC = 1;

    private const VTYPE_VALUE = 4;

    private const VTYPE_KEY = 5;

    private const VTYPE_OPAQUE = 6;

    private const VTYPE_MSGFLAGS = 7;

    private const VTYPE_HEADER = 9;

    private const HEADER = <<<'C'
        typedef struct rd_kafka_s rd_kafka_t;
        typedef struct rd_kafka_conf_s rd_kafka_conf_t;
        typedef struct rd_kafka_topic_s rd_kafka_topic_t;
        typedef struct rd_kafka_topic_conf_s rd_kafka_topic_conf_t;
        typedef struct rd_kafka_queue_s rd_kafka_queue_t;
        typedef struct rd_kafka_op_s rd_kafka_event_t;
        typedef struct rd_kafka_topic_partition_list_s rd_kafka_topic_partition_list_t;
        typedef struct rd_kafka_headers_s rd_kafka_headers_t;
        typedef struct rd_kafka_error_s rd_kafka_error_t;

        typedef struct rd_kafka_message_s {
            int err;
            rd_kafka_topic_t *rkt;
            int32_t partition;
            void *payload;
            size_t len;
            void *key;
            size_t key_len;
            int64_t offset;
            void *_private;
        } rd_kafka_message_t;

        typedef struct rd_kafka_vu_s {
            int vtype;
            union {
                const char *cstr;
                rd_kafka_topic_t *rkt;
                int i;
                int32_t i32;
                int64_t i64;
                struct { void *ptr; size_t size; } mem;
                struct { const char *name; const void *val; ssize_t size; } header;
                rd_kafka_headers_t *headers;
                void *ptr;
                char _pad[64];
            } u;
        } rd_kafka_vu_t;

        const char *rd_kafka_version_str(void);
        const char *rd_kafka_err2str(int err);
        int rd_kafka_last_error(void);

        rd_kafka_conf_t *rd_kafka_conf_new(void);
        int rd_kafka_conf_set(rd_kafka_conf_t *conf, const char *name, const char *value, char *errstr, size_t errstr_size);
        void rd_kafka_conf_set_events(rd_kafka_conf_t *conf, int events);
        void rd_kafka_conf_destroy(rd_kafka_conf_t *conf);

        rd_kafka_t *rd_kafka_new(int type, rd_kafka_conf_t *conf, char *errstr, size_t errstr_size);
        void rd_kafka_destroy(rd_kafka_t *rk);

        rd_kafka_topic_t *rd_kafka_topic_new(rd_kafka_t *rk, const char *topic, rd_kafka_topic_conf_t *conf);
        void rd_kafka_topic_destroy(rd_kafka_topic_t *rkt);
        int rd_kafka_produce(rd_kafka_topic_t *rkt, int32_t partition, int msgflags, const char *payload, size_t len, const char *key, size_t keylen, void *msg_opaque);
        int rd_kafka_flush(rd_kafka_t *rk, int timeout_ms);
        int rd_kafka_outq_len(rd_kafka_t *rk);

        rd_kafka_queue_t *rd_kafka_queue_get_main(rd_kafka_t *rk);
        void rd_kafka_queue_destroy(rd_kafka_queue_t *rkqu);
        rd_kafka_event_t *rd_kafka_queue_poll(rd_kafka_queue_t *rkqu, int timeout_ms);
        int rd_kafka_event_type(const rd_kafka_event_t *rkev);
        const rd_kafka_message_t *rd_kafka_event_message_next(rd_kafka_event_t *rkev);
        int rd_kafka_event_error(rd_kafka_event_t *rkev);
        const char *rd_kafka_event_error_string(rd_kafka_event_t *rkev);
        int rd_kafka_event_error_is_fatal(rd_kafka_event_t *rkev);
        void rd_kafka_event_destroy(rd_kafka_event_t *rkev);

        int rd_kafka_poll_set_consumer(rd_kafka_t *rk);
        rd_kafka_topic_partition_list_t *rd_kafka_topic_partition_list_new(int size);
        void *rd_kafka_topic_partition_list_add(rd_kafka_topic_partition_list_t *rktparlist, const char *topic, int32_t partition);
        void rd_kafka_topic_partition_list_destroy(rd_kafka_topic_partition_list_t *rkparlist);
        int rd_kafka_subscribe(rd_kafka_t *rk, const rd_kafka_topic_partition_list_t *topics);
        rd_kafka_message_t *rd_kafka_consumer_poll(rd_kafka_t *rk, int timeout_ms);
        int rd_kafka_commit_message(rd_kafka_t *rk, const rd_kafka_message_t *rkmessage, int async);
        int rd_kafka_consumer_close(rd_kafka_t *rk);
        void rd_kafka_message_destroy(rd_kafka_message_t *rkmessage);

        rd_kafka_error_t *rd_kafka_produceva(rd_kafka_t *rk, const rd_kafka_vu_t *vus, size_t cnt);
        int rd_kafka_error_code(const rd_kafka_error_t *error);
        const char *rd_kafka_error_string(const rd_kafka_error_t *error);
        void rd_kafka_error_destroy(rd_kafka_error_t *error);
        int rd_kafka_message_headers(const rd_kafka_message_t *rkmessage, rd_kafka_headers_t **hdrsp);
        int rd_kafka_header_get_all(const rd_kafka_headers_t *hdrs, size_t idx, const char **namep, const void **valuep, size_t *sizep);
        C;

    /** @var array<string, self> */
    private static array $loaded = [];

    private function __construct(private readonly FFI $ffi) {}

    /**
     * @param  list<mixed>  $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->ffi->{$name}(...$arguments);
    }

    /** A zeroed buffer for the library to write an error message into. */
    public function buffer(int $size = 512): CData
    {
        return $this->ffi->new("char[{$size}]");
    }

    /**
     * The parts of a message (rd_kafka_message_t) the client reads.
     *
     * @return array{err: int, key: string, value: string}
     */
    public static function read(CData $message): array
    {
        $m = self::shape($message);

        return [
            'err' => $m->err,
            'key' => $m->key !== null && $m->key_len > 0 ? FFI::string($m->key, $m->key_len) : '',
            'value' => $m->payload !== null && $m->len > 0 ? FFI::string($m->payload, $m->len) : '',
        ];
    }

    /**
     * A consumed message's headers, by name (the last value wins when a name
     * repeats).
     *
     * @return array<string, string>
     */
    public function headers(CData $message): array
    {
        $list = $this->ffi->new('rd_kafka_headers_t*');

        if ($this->rd_kafka_message_headers($message, FFI::addr($list)) !== 0) {
            return []; // RD_KAFKA_RESP_ERR__NOENT: the message has none.
        }

        $headers = [];
        $name = $this->ffi->new('const char*');
        $value = $this->ffi->new('const void*');
        $size = $this->ffi->new('size_t');

        for ($i = 0; $this->rd_kafka_header_get_all($list, $i, FFI::addr($name), FFI::addr($value), FFI::addr($size)) === 0; $i++) {
            /** @var CData $name */
            /** @var CData|null $value */
            $length = (int) $size->cdata; // @phpstan-ignore property.notFound (a scalar CData's value)
            $headers[FFI::string($name)] = $value !== null && $length > 0 ? FFI::string($value, $length) : '';
        }

        return $headers;
    }

    /**
     * Queues one message with its headers (rd_kafka_produceva).
     *
     * Every byte is copied by the library (RD_KAFKA_MSG_F_COPY), so the
     * buffers built here are freed before returning. $opaque is handed back
     * with the delivery report, which is how a batch learns which of its
     * messages failed; it must stay allocated until that report is read.
     *
     * @param  array<string, string>  $headers
     * @return array{0: int, 1: string} error code (0 = queued) and reason
     */
    public function produce(CData $client, string $topic, string $key, string $value, array $headers, CData $opaque): array
    {
        $count = 5 + count($headers);
        $fields = $this->ffi->new("rd_kafka_vu_t[{$count}]");
        $owned = [];

        $bytes = function (string $text, bool $terminated = false) use (&$owned): CData {
            $length = strlen($text) + ($terminated ? 1 : 0);
            $buffer = $this->ffi->new('char['.max(1, $length).']', false);
            FFI::memcpy($buffer, $text.($terminated ? "\0" : ''), $length);
            $owned[] = $buffer;

            return $buffer;
        };

        $set = function (int $index, int $type, Closure $fill) use ($fields): void {
            /** @var \stdClass $field a C struct field; the type checker cannot see its members */
            $field = $fields[$index];
            $field->vtype = $type;
            $fill($field->u);
        };

        $set(0, self::VTYPE_TOPIC, fn (object $u) => $u->cstr = $this->ffi->cast('char*', FFI::addr($bytes($topic, true))));
        $set(1, self::VTYPE_MSGFLAGS, fn (object $u) => $u->i = self::MSG_F_COPY);
        $set(2, self::VTYPE_VALUE, function (object $u) use ($bytes, $value): void {
            $u->mem->ptr = $this->ffi->cast('void*', FFI::addr($bytes($value)));
            $u->mem->size = strlen($value);
        });
        $set(3, self::VTYPE_KEY, function (object $u) use ($bytes, $key): void {
            $u->mem->ptr = $this->ffi->cast('void*', FFI::addr($bytes($key)));
            $u->mem->size = strlen($key);
        });
        $set(4, self::VTYPE_OPAQUE, fn (object $u) => $u->ptr = $this->ffi->cast('void*', FFI::addr($opaque)));

        $index = 5;
        foreach ($headers as $name => $text) {
            $set($index++, self::VTYPE_HEADER, function (object $u) use ($bytes, $name, $text): void {
                $u->header->name = $this->ffi->cast('char*', FFI::addr($bytes((string) $name, true)));
                $u->header->val = $this->ffi->cast('void*', FFI::addr($bytes($text)));
                $u->header->size = strlen($text);
            });
        }

        try {
            $error = $this->rd_kafka_produceva($client, $fields, $count);

            if ($error === null) {
                return [0, ''];
            }

            $result = [(int) $this->rd_kafka_error_code($error), (string) $this->rd_kafka_error_string($error)];
            $this->rd_kafka_error_destroy($error);

            return $result;
        } finally {
            foreach ($owned as $buffer) {
                FFI::free($buffer);
            }
        }
    }

    /** A number the library carries with a message and returns in its report. */
    public function opaque(int $value): CData
    {
        $cell = $this->ffi->new('intptr_t', false);
        // A scalar CData's value is its `cdata` field, which the type checker cannot see.
        $cell->cdata = $value; // @phpstan-ignore property.notFound

        return $cell;
    }

    /** Reads back the number opaque() stored, from a delivery report. */
    public function opaqueOf(CData $message): int
    {
        $m = self::privateOf($message);

        return $m->_private === null ? -1 : (int) $this->ffi->cast('intptr_t*', $m->_private)[0];
    }

    /**
     * Lets the type checker see the message's private field; CData declares none.
     *
     * @return object{_private: CData|null}
     */
    private static function privateOf(object $message): object
    {
        /** @var object{_private: CData|null} $message */
        return $message;
    }

    public static function freeOpaque(CData $cell): void
    {
        FFI::free($cell);
    }

    /**
     * Lets the type checker see the struct's fields; CData has none declared.
     *
     * @return object{err: int, key: CData|null, key_len: int, payload: CData|null, len: int}
     */
    private static function shape(object $message): object
    {
        /** @var object{err: int, key: CData|null, key_len: int, payload: CData|null, len: int} $message */
        return $message;
    }

    /**
     * @throws KafkaException when the library or FFI is missing
     */
    public static function load(?string $path = null): self
    {
        $path ??= (string) config('services.kafka.library', 'librdkafka.so.1');

        if (! isset(self::$loaded[$path])) {
            if (! extension_loaded('ffi')) {
                throw new KafkaException('The PHP FFI extension is not loaded.');
            }

            try {
                self::$loaded[$path] = new self(FFI::cdef(self::HEADER, $path));
            } catch (Throwable $e) {
                throw new KafkaException("librdkafka could not be loaded from {$path}: {$e->getMessage()}", previous: $e);
            }
        }

        return self::$loaded[$path];
    }

    /**
     * A configuration object with the given settings applied.
     *
     * @param  array<string, string>  $settings
     */
    public static function conf(self $lib, array $settings): CData
    {
        $conf = $lib->rd_kafka_conf_new();
        $error = $lib->buffer();

        foreach ($settings as $name => $value) {
            if ($lib->rd_kafka_conf_set($conf, $name, $value, $error, 512) !== 0) {
                $lib->rd_kafka_conf_destroy($conf);

                throw new KafkaException("Kafka setting {$name} refused: ".FFI::string($error));
            }
        }

        return $conf;
    }

    /** Creates a client; the configuration then belongs to it. */
    public static function client(self $lib, int $type, CData $conf): CData
    {
        $error = $lib->buffer();
        $client = $lib->rd_kafka_new($type, $conf, $error, 512);

        if ($client === null) {
            $lib->rd_kafka_conf_destroy($conf);

            throw new KafkaException('Kafka client could not be created: '.FFI::string($error));
        }

        return $client;
    }

    public static function error(self $lib, int $code): string
    {
        return (string) $lib->rd_kafka_err2str($code);
    }
}
