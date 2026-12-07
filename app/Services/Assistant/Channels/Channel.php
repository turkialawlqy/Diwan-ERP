<?php

namespace App\Services\Assistant\Channels;

use App\Models\Company;

/** An incoming messaging channel: reads the provider's webhook body, fetches a file, answers the sender. */
interface Channel
{
    public const MAX_BYTES = 15 * 1024 * 1024;

    public const MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'application/pdf' => 'pdf'];

    /**
     * @return array<int, array{external_id: string, identifier: string, sender_name: ?string, body: ?string, file: ?array}>
     */
    public function parse(array $payload): array;

    /** @return array{contents: string, mime: string, name: string}|null */
    public function download(Company $company, array $file): ?array;

    public function send(Company $company, string $to, string $text): bool;

    /** @return array{ok: bool, message: string} */
    public function test(Company $company): array;
}
