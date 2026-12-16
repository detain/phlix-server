<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\WebSocket;

use Phlix\Server\WebSocket\ConnectionInterface;

/**
 * Test double for ConnectionInterface that properly tracks state.
 *
 * Unlike PHPUnit mocks of the concrete Connection class, this correctly
 * maintains the relationship between setAuthenticated() and getUserId().
 */
class TestConnection implements ConnectionInterface
{
    private string $id;

    private bool $authenticated = false;

    private ?string $userId = null;

    private ?string $sessionId = null;

    /** @var array<string, mixed> */
    private array $sessionData = [];

    /** @var list<array<array-key, mixed>> */
    private array $sentMessages = [];

    private bool $closed = false;

    private int $lastActivity = 0;

    public function __construct(string $id = 'test-conn-id')
    {
        $this->id = $id;
        $this->lastActivity = time();
    }

    #[\Override]
    public function getId(): string
    {
        return $this->id;
    }

    #[\Override]
    public function send(string|array $data): bool
    {
        $this->sentMessages[] = is_array($data) ? $data : ['raw' => $data];
        $this->lastActivity = time();
        return true;
    }

    #[\Override]
    public function sendMessage(string $type, array $data = []): void
    {
        $this->sentMessages[] = ['type' => $type, 'data' => $data];
    }

    #[\Override]
    public function close(): void
    {
        $this->closed = true;
    }

    #[\Override]
    public function updateActivity(): void
    {
        $this->lastActivity = time();
    }

    #[\Override]
    public function getLastActivity(): int
    {
        return $this->lastActivity;
    }

    #[\Override]
    public function isAuthenticated(): bool
    {
        return $this->authenticated;
    }

    #[\Override]
    public function setAuthenticated(bool $authenticated, ?string $userId = null): void
    {
        $this->authenticated = $authenticated;
        $this->userId = $userId;
    }

    #[\Override]
    public function getUserId(): ?string
    {
        return $this->userId;
    }

    #[\Override]
    public function setSessionId(?string $sessionId): void
    {
        $this->sessionId = $sessionId;
    }

    #[\Override]
    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    #[\Override]
    public function set(string $key, mixed $value): void
    {
        $this->sessionData[$key] = $value;
    }

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->sessionData[$key] ?? $default;
    }

    #[\Override]
    public function has(string $key): bool
    {
        return isset($this->sessionData[$key]);
    }

    #[\Override]
    public function remove(string $key): void
    {
        unset($this->sessionData[$key]);
    }

    #[\Override]
    public function getAll(): array
    {
        return $this->sessionData;
    }

    /**
     * Get all messages sent via send() or sendMessage().
     *
     * Flat canonical frames (Messages::frame) arrive through send() and are
     * captured verbatim; sendMessage() frames carry the nested 'data' key.
     *
     * @return list<array<array-key, mixed>>
     */
    public function getSentMessages(): array
    {
        return $this->sentMessages;
    }

    /**
     * Get all captured frames of a specific top-level type (flat or nested).
     *
     * @param string $type Message type to filter by
     * @return list<array<array-key, mixed>>
     */
    public function framesOfType(string $type): array
    {
        $messages = [];
        foreach ($this->sentMessages as $msg) {
            if (($msg['type'] ?? '') === $type) {
                $messages[] = $msg;
            }
        }

        return $messages;
    }

    public function wasClosed(): bool
    {
        return $this->closed;
    }
}
