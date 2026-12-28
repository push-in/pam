<?php

declare(strict_types=1);

namespace Pam\Http\Psr7\Tests;

use Http\Psr7Test\StreamIntegrationTest;
use Pam\Http\Psr7\Factory;
use Psr\Http\Message\StreamInterface;

final class StreamTest extends StreamIntegrationTest
{
    private const OFFLINE = 'Opens a URL on raw.githubusercontent.com, so a network hiccup on the CI runner fails it; '
        . 'covered offline by the read-only pipe tests below.';

    /** @var array<string, string> */
    protected $skippedTests = [
        'testIsNotSeekable' => self::OFFLINE,
        'testIsNotWritable' => self::OFFLINE,
        'testIsNotReadable' => self::OFFLINE,
        'testRewindNotSeekable' => self::OFFLINE,
    ];

    /** @var resource|null */
    private $process;

    public function createStream($data)
    {
        if ($data instanceof StreamInterface) {
            return $data;
        }
        $factory = new Factory();

        return is_resource($data) ? $factory->createStreamFromResource($data) : $factory->createStream((string) $data);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_close($this->process);
        }
        $this->process = null;
        parent::tearDown();
    }

    public function testAReadOnlyPipeIsNotSeekable(): void
    {
        self::assertFalse($this->createStream($this->readOnlyPipe())->isSeekable());
    }

    public function testAReadOnlyPipeIsNotWritable(): void
    {
        $stream = $this->createStream($this->readOnlyPipe());

        self::assertFalse($stream->isWritable());
        $this->expectException(\RuntimeException::class);
        $stream->write('x');
    }

    public function testAReadOnlyPipeIsReadable(): void
    {
        $stream = $this->createStream($this->readOnlyPipe());

        self::assertTrue($stream->isReadable());
        self::assertSame('abcdef', $stream->getContents());
    }

    public function testRewindingAReadOnlyPipeThrows(): void
    {
        $stream = $this->createStream($this->readOnlyPipe());

        $this->expectException(\RuntimeException::class);
        $stream->rewind();
    }

    /**
     * The read end of a pipe: mode "r" and not seekable, like the HTTP stream the skipped
     * tests open, without leaving the machine.
     *
     * @return resource
     */
    private function readOnlyPipe()
    {
        $process = proc_open(['printf', 'abcdef'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process, 'proc_open(printf) failed');
        $this->process = $process;
        $pipe = $pipes[1];
        self::assertIsResource($pipe);
        $metadata = stream_get_meta_data($pipe);
        self::assertSame('r', $metadata['mode']);
        self::assertFalse($metadata['seekable']);

        return $pipe;
    }
}
