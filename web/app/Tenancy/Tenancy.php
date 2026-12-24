<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Current tenant of the request. The database filters on the same value, so a
 * forgotten "where" in the code still cannot reach another tenant.
 */
final class Tenancy
{
    private ?string $id = null;

    public function id(): ?string
    {
        return $this->id;
    }

    public function idOrFail(): string
    {
        return $this->id ?? throw new RuntimeException('No tenant in this context.');
    }

    public function enter(string $id): void
    {
        DB::connection('app')->select("select set_config('app.tenant_id', ?, false)", [$id]);
        $this->id = $id;
    }

    public function leave(): void
    {
        $this->id = null;
        DB::connection('app')->select("select set_config('app.tenant_id', '', false)");
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function run(string $id, callable $work): mixed
    {
        $before = $this->id;
        $this->enter($id);
        try {
            return $work();
        } finally {
            $before === null ? $this->leave() : $this->enter($before);
        }
    }
}
