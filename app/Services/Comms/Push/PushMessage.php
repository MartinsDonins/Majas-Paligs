<?php

declare(strict_types=1);

namespace App\Services\Comms\Push;

use JsonException;

/**
 * The payload of one Web Push message. By design it holds NO personal data and no staff-written text: the house's
 * short name, a fixed per-category sentence in the recipient's language, a same-origin path and a tag (UI-006).
 * PushPayloadTest checks every category in LV and RU against e-mail / phone / plate shapes.
 */
final readonly class PushMessage
{
    public function __construct(
        public string $title,
        public string $body,
        public string $path,
        public string $tag,
    ) {}

    /**
     * @throws JsonException
     */
    public function toJson(): string
    {
        return json_encode(['title' => $this->title, 'body' => $this->body, 'url' => $this->path, 'tag' => $this->tag], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{title: string, body: string, path: string, tag: string}
     */
    public function toArray(): array
    {
        return ['title' => $this->title, 'body' => $this->body, 'path' => $this->path, 'tag' => $this->tag];
    }

    /**
     * @param  array{title: string, body: string, path: string, tag: string}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['title'], $data['body'], $data['path'], $data['tag']);
    }
}
