<?php

declare(strict_types=1);

namespace App\Modules\Voice;

/** AGI over a stream: the environment block first, then one command and one reply at a time. */
final class AgiConnection implements AgiChannel
{
    /** @var array<string, string> */
    private array $variables = [];

    /** @param resource $stream */
    public function __construct(private $stream)
    {
        while (($line = fgets($this->stream, 2048)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                return;
            }
            if (preg_match('/^agi_([a-z0-9_]+):\s?(.*)$/D', $line, $match) === 1) {
                $this->variables[$match[1]] = $match[2];
            }
        }
        throw new ChannelGone('The call server closed the conversation.');
    }

    public function variables(): array
    {
        return $this->variables;
    }

    public function send(string $command): AgiReply
    {
        if (preg_match('/[\r\n]/', $command) === 1) {
            throw new \InvalidArgumentException('An AGI command is a single line.');
        }
        if (@fwrite($this->stream, $command."\n") === false) {
            throw new ChannelGone('The call server closed the conversation.');
        }
        $line = fgets($this->stream, 4096);
        if ($line === false) {
            throw new ChannelGone('The call server closed the conversation.');
        }
        $reply = AgiReply::parse($line);
        if ($reply->code === 511 || $reply->code === 0) {
            throw new ChannelGone('The caller hung up.');
        }

        return $reply;
    }
}
