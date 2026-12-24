<?php

namespace App\Http\Controllers;

use App\Models\Transfer;
use App\Services\Migrations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class TransferActionController
{
    public function __construct(private readonly Migrations $migrations) {}

    private function find(string $id): Transfer
    {
        Gate::authorize('manage');

        return Transfer::query()->findOrFail($id);
    }

    public function check(Request $request, string $transfer): JsonResponse
    {
        return new JsonResponse(['queued' => $this->migrations->queue($this->find($transfer), 'check', $this->ids($request))]);
    }

    public function sync(Request $request, string $transfer): JsonResponse
    {
        return new JsonResponse(['queued' => $this->migrations->queue($this->find($transfer), 'sync', $this->ids($request))]);
    }

    public function launch(string $transfer): JsonResponse
    {
        return new JsonResponse(['state' => $this->migrations->requestLaunch($this->find($transfer))]);
    }

    public function stop(string $transfer): JsonResponse
    {
        return new JsonResponse(['stopping' => $this->migrations->stop($this->find($transfer))]);
    }

    /** @return list<string>|null */
    private function ids(Request $request): ?array
    {
        return $request->validate(['mailboxes' => 'sometimes|array|max:2000', 'mailboxes.*' => 'uuid'])['mailboxes'] ?? null;
    }
}
