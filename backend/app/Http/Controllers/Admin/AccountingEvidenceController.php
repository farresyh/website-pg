<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreAccountingEvidenceRequest;
use App\Models\AccountingEvidence;
use App\Services\Accounting\AccountingEvidenceService;
use App\Services\Accounting\EvidenceSubject;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** ADR-083 2026-11-25 addendum, decision 6: late proof or a written reason for a record that moved real money. */
class AccountingEvidenceController extends Controller
{
    public function store(StoreAccountingEvidenceRequest $request, AccountingEvidenceService $evidence): JsonResponse
    {
        $row = $evidence->add(
            EvidenceSubject::from($request->validated('subject_type')),
            (int) $request->validated('subject_id'),
            $request->file('file'),
            $request->validated('note'),
            $request->user()->id,
        );

        return response()->json(['evidence' => $row], 201);
    }

    public function download(AccountingEvidence $evidence): StreamedResponse
    {
        $path = $evidence->path ?? abort(404);

        return Storage::disk(config('filesystems.accounting_disk'))->download($path, $evidence->original_name ?? basename($path));
    }
}
