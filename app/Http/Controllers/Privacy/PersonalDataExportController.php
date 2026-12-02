<?php

namespace App\Http\Controllers\Privacy;

use App\Http\Controllers\Controller;
use App\Services\Privacy\PersonalDataExport;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * EA-7 (D-02): the signed-in person downloads their own data. POST only (a link or a prefetch never starts it), the file is built on the spot
 * and never stored, and it is never shared with anyone else's session.
 */
class PersonalDataExportController extends Controller
{
    public function __invoke(Request $request, PersonalDataExport $export): StreamedResponse
    {
        $document = $export->build($request->user());
        $name = 'dot-finance-my-data-'.now()->format('Ymd-His').'.json';

        return response()->streamDownload(function () use ($document): void {
            echo json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }, $name, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
