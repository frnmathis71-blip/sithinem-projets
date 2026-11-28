<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/** Content-Security-Policy violation reports sent by browsers, to know when the script policy can be enforced. */
class CspReportController extends Controller
{
    public function store(Request $request): Response
    {
        $content = $request->getContent();
        $payload = strlen($content) <= 8192 ? json_decode($content, true) : null;
        $report = is_array($payload) ? ($payload['csp-report'] ?? $payload) : null;
        if (is_array($report)) {
            // Only short, known fields: the body is written by anyone and must not flood the logs.
            $fields = [];
            foreach (['document-uri', 'violated-directive', 'effective-directive', 'blocked-uri', 'source-file', 'line-number'] as $field) {
                if (isset($report[$field]) && is_scalar($report[$field])) {
                    $fields[$field] = mb_substr((string) $report[$field], 0, 300);
                }
            }
            if ($fields !== []) {
                Log::channel('security')->info('csp_violation', $fields);
            }
        }

        return response()->noContent();
    }
}
