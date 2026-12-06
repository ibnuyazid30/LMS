<?php
declare(strict_types=1);

namespace App\Http\Session;

interface SessionStore
{
    public function start(): void;

    public function get(string $key, mixed $default = null): mixed;

    public function set(string $key, mixed $value): void;

    public function remove(string $key): void;

    /** Ganti session id (wajib setelah login untuk mencegah session fixation). */
    public function regenerate(): void;

    public function destroy(): void;

    /** Lepas lock session lebih awal (dipakai endpoint ringan seperti autosave). */
    public function close(): void;

    public function flash(string $type, string $message): void;

    /** @return list<array{type:string,message:string}> */
    public function takeFlashes(): array;
}
