<?php

namespace OakStack\LaravelReportBuilder\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OakStack\LaravelReportBuilder\Export\Exporter;
use OakStack\LaravelReportBuilder\Export\ReportExport;
use OakStack\LaravelReportBuilder\Saved\SavedReport;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportController
{
    public function store(Request $request, string $slug): JsonResponse
    {
        $input = $request->validate([
            'format' => ['required', Rule::in(array_keys(Exporter::FORMATS))],
            'filter' => ['array'],
        ]);

        $saved = SavedReport::readableBy($request->user())->where('slug', $slug)->firstOrFail();
        $report = $saved->open($request->user(), $request->input('filter', []));

        return response()->json([
            'data' => ReportExport::start($report, $input['format'], $request->user(), $saved->slug, $saved->id),
        ], 202);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->find($request, $id)]);
    }

    public function download(Request $request, string $id): StreamedResponse
    {
        $export = $this->find($request, $id);

        abort_unless($export->status === ReportExport::DONE, 409, 'This export is not finished.');

        return $export->download();
    }

    private function find(Request $request, string $id): ReportExport
    {
        return ReportExport::ownedBy($request->user())->findOrFail($id);
    }
}
