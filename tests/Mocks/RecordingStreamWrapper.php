<?php

namespace Plank\Mediable\Tests\Mocks;

/**
 * Fake http(s) stream, so we can test requests without a network.
 */
class RecordingStreamWrapper
{
    /** @var resource|null */
    public $context;

    /** @var list<array{url: string, options: array<string, array<string, mixed>>}> */
    public static array $requests = [];

    public static function register(): void
    {
        self::$requests = [];
        foreach (['http', 'https'] as $scheme) {
            stream_wrapper_unregister($scheme);
            stream_wrapper_register($scheme, self::class, STREAM_IS_URL);
        }
    }

    public static function restore(): void
    {
        foreach (['http', 'https'] as $scheme) {
            stream_wrapper_restore($scheme);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$requests[] = [
            'url' => $path,
            'options' => $this->context ? stream_context_get_options($this->context) : [],
        ];

        return true;
    }

    public function stream_read(int $count): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }
}
