<?php

namespace App\Http\Controllers;

use App\Services\DiAnalyzerService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DiAnalyzerController extends Controller
{
    public function __construct(
        private readonly DiAnalyzerService $analyzer
    ) {}

    public function index()
    {
        return view('welcome');
    }

    public function scan(Request $request): JsonResponse
    {
        $request->validate([
            'path' => ['required', 'string'],
            'skip_vendor' => ['boolean'],
        ]);

        $path = $request->string('path')->trim()->toString();

        if (! file_exists($path)) {
            return response()->json(['error' => 'Path does not exist.'], 422);
        }

        $matches = $this->analyzer->scan($path, $request->boolean('skip_vendor', true));
        $stats   = $this->analyzer->stats($matches);

        return response()->json([
            'matches' => $matches,
            'stats'   => $stats,
        ]);
    }

    public function export(Request $request): StreamedResponse|JsonResponse
    {
        $request->validate([
            'matches' => ['required', 'array'],
            'format'  => ['required', 'in:csv,json'],
        ]);

        $matches = $request->input('matches');
        $format  = $request->input('format');
        $filename = 'di_analysis_' . now()->format('Ymd_His');

        if ($format === 'json') {
            return response()->streamDownload(
                fn () => print json_encode($matches, JSON_PRETTY_PRINT),
                "{$filename}.json",
                ['Content-Type' => 'application/json']
            );
        }

        return response()->streamDownload(function () use ($matches) {
            $out = fopen('php://output', 'w');
            if (! empty($matches)) {
                fputcsv($out, array_keys($matches[0]));
                foreach ($matches as $row) {
                    fputcsv($out, $row);
                }
            }
            fclose($out);
        }, "{$filename}.csv", ['Content-Type' => 'text/csv']);
    }
}