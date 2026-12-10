<?php

declare(strict_types=1);

namespace App\Services\Notify;

/**
 * One message to one resident, already rendered in the RECIPIENT's language (round 5, PARK-020). By design it holds no
 * personal data and no text a neighbour typed: a title, a fixed sentence with the house name / reason / time, a
 * same-origin path and a tag. The shape (title, body, path, tag) is the one a Web Push payload needs, so a push channel
 * can send it unchanged.
 */
final readonly class ResidentMessage
{
    public function __construct(
        public string $title,
        public string $body,
        public string $path,
        public string $tag,
        public ?string $line = null,
    ) {}

    /**
     * @return array{title: string, body: string, path: string, tag: string}
     */
    public function toPushArray(): array
    {
        return ['title' => $this->title, 'body' => $this->body, 'path' => $this->path, 'tag' => $this->tag];
    }
}
