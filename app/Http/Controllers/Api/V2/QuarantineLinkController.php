<?php

namespace App\Http\Controllers\Api\V2;

use App\Exceptions\ProblemException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V2\QuarantineLinkRequest;
use App\Http\Resources\Api\V2\QuarantineItemDetailsResource;
use App\Http\Resources\Api\V2\QuarantineItemResource;
use App\Services\Quarantine\QuarantineActionService;
use App\Services\Quarantine\QuarantineLinkThrottle;
use App\Services\Quarantine\QuarantineMessageParser;
use App\Services\Quarantine\QuarantineQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The public operations behind the links of a quarantine notification email (legacy `qhandler.php`
 * and `inc/ajax/qitem_details.php?hash=`). The link's secret is the only credential; it arrives in
 * the JSON body and is never returned, logged or audited. Opening a link reaches neither operation:
 * both are POST behind the anti-forgery token, and only confirm() changes an item.
 */
class QuarantineLinkController extends Controller
{
    /** The confirmation screen's data: the headers and the spam filter's verdict. Read-only. */
    public function preview(QuarantineLinkRequest $request, QuarantineLinkThrottle $throttle, QuarantineQuery $query, QuarantineMessageParser $parser): JsonResponse
    {
        $throttle->attempt((string) $request->ip());

        $item = $query->notificationItem($request->validated('token'), withHeaders: true);
        $recipient = (string) $item->getRawOriginal('rcpt');
        $action = (string) $item->getRawOriginal('action');
        // Only complete headers are parsed: no body, attachment or authentication metadata is returned.
        $headers = preg_split('/\r?\n\r?\n/', (string) $item->getRawOriginal('header_prefix'), 2) ?: [];
        $parsed = count($headers) === 2 ? $parser->parse($headers[0]."\r\n\r\n", $recipient, false) : null;

        return response()->json(['data' => [
            'subject' => ($parsed->subject ?? '') ?: (string) $item->getRawOriginal('subject'),
            'headerFrom' => $parsed->from ?? '',
            'sender' => (string) $item->getRawOriginal('sender'),
            'recipients' => $parsed->recipients ?? [['address' => $recipient, 'source' => 'envelope']],
            'score' => $item->score,
            'action' => QuarantineItemResource::ACTIONS[$action] ?? 'other',
            'filterAction' => $action,
            'symbols' => QuarantineItemDetailsResource::symbols($item->getRawOriginal('symbols')),
            'fuzzyHashes' => QuarantineItemDetailsResource::strings($item->getRawOriginal('fuzzy_hashes')),
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Releases (without learning) or deletes the link's item; audited by the service. */
    public function confirm(QuarantineLinkRequest $request, QuarantineLinkThrottle $throttle, QuarantineActionService $actions): Response
    {
        $throttle->attempt((string) $request->ip());

        try {
            $actions->confirmNotification($request->validated('token'), $request->validated('action') === 'release');
        } catch (ProblemException $failure) {
            // The public confirmation never returns SMTP replies or internal dependency details:
            // only the problem type and when to retry.
            throw new ProblemException($failure->type, null, [], array_intersect_key($failure->headers, ['Retry-After' => true]));
        }

        return response()->noContent();
    }
}
