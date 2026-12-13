<?php

namespace Tests\Unit;

use App\Channels\Instagram\InstagramInboundParser;
use App\Channels\Messenger\MessengerInboundParser;
use PHPUnit\Framework\TestCase;

class MetaEchoParserTest extends TestCase
{
    private function payload(): array
    {
        return ['object' => 'instagram', 'entry' => [[
            'id' => '178',
            'messaging' => [
                ['sender' => ['id' => '151'], 'recipient' => ['id' => '178'], 'timestamp' => 1797187710678,
                    'message' => ['mid' => 'm1', 'text' => 'Test']],
                ['sender' => ['id' => '178'], 'recipient' => ['id' => '151'], 'timestamp' => 1797187725439,
                    'message' => ['mid' => 'm2', 'text' => 'Hola, soy un bot', 'is_echo' => true]],
            ],
        ]]];
    }

    public function test_instagram_ignores_echoes(): void
    {
        $result = (new InstagramInboundParser)->parse($this->payload());

        $this->assertCount(1, $result->messages);
        $this->assertSame('Test', $result->messages[0]->body);
    }

    public function test_messenger_ignores_echoes(): void
    {
        $result = (new MessengerInboundParser)->parse(['object' => 'page'] + $this->payload());

        $this->assertCount(1, $result->messages);
        $this->assertSame('Test', $result->messages[0]->body);
    }
}
