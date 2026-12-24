<?php

namespace App\Http\Controllers;

use App\Models\Mailbox;
use App\Models\Run;
use App\Models\Transfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** Live figures, read every few seconds by the follow-up pages. */
final class TransferStatusController
{
    public function show(string $transfer): JsonResponse
    {
        $transfer = Transfer::query()->findOrFail($transfer);
        $boxes = $transfer->mailboxes()->orderBy('priority')->orderBy('source_user')->get();
        $runs = Run::query()->whereIn('mailbox_id', $boxes->modelKeys())->where('state', 'running')
            ->get(['mailbox_id', 'progress', 'started_at'])->keyBy('mailbox_id');

        return new JsonResponse([
            'id' => $transfer->id, 'name' => $transfer->name, 'state' => $transfer->state,
            'counts' => $boxes->countBy('state'),
            'mailboxes' => $boxes->map(fn (Mailbox $b): array => [
                'id' => $b->id, 'source' => $b->source_user, 'dest' => $b->dest_user, 'state' => $b->state, 'reason' => $b->reason,
                'progress' => $runs->get($b->id)?->progress, 'last_success_at' => $b->last_success_at,
            ]),
        ]);
    }

    public function log(string $run): Response
    {
        return new Response((string) Run::query()->findOrFail($run)->log, 200,
            ['Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff']);
    }
}
