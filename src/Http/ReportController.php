<?php

namespace OakStack\LaravelReportBuilder\Http;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use OakStack\LaravelReportBuilder\Exceptions\InvalidDefinition;
use OakStack\LaravelReportBuilder\Filters\Filter;
use OakStack\LaravelReportBuilder\ReportSource;
use OakStack\LaravelReportBuilder\Saved\Definition;
use OakStack\LaravelReportBuilder\Saved\SavedReport;

class ReportController
{
    /** The saved reports, and what new ones can be made of. */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => SavedReport::readableBy($request->user())->orderBy('name')->orderBy('id')->get()
                ->map(fn (SavedReport $report) => Arr::except($report->toArray(), 'definition')),
            'sources' => (object) array_map(
                fn (ReportSource $source) => ['columns' => $source->headings()],
                Definition::sourcesFor($request->user()),
            ),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'source' => ['required', 'string'],
            'definition' => ['required', 'array'],
            'is_public' => ['boolean'],
        ]);

        // From the request, because validate() keeps only the parts of an array that have rules.
        $definition = $request->input('definition');

        try {
            Definition::build($input['source'], $definition, $request->user())->check();
        } catch (QueryException) {
            throw new InvalidDefinition('The database cannot compute this. Is there a sum over a text column?');
        }

        $report = SavedReport::store([
            'name' => $input['name'],
            'source' => $input['source'],
            'definition' => $definition,
            'is_public' => $request->boolean('is_public'),
            'created_by' => (string) $request->user()->getAuthIdentifier(),
        ]);

        return response()->json(['data' => $report], 201);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['array'],
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'between:1,200'],
        ]);

        $saved = SavedReport::readableBy($request->user())->where('slug', $slug)->firstOrFail();
        $report = $saved->open($request->user(), $request->query('filter', []));

        return response()->json([
            'report' => $saved,
            'filters' => array_map(fn (Filter $filter) => $filter->describe(), $report->filters()),
        ] + $report->paginate((int) ($input['per_page'] ?? 50), (int) ($input['page'] ?? 1))->toArray());
    }

    /** Only by whoever saved it. Files that were exported from it stay until they expire. */
    public function destroy(Request $request, string $slug): Response
    {
        SavedReport::readableBy($request->user())
            ->where('created_by', (string) $request->user()->getAuthIdentifier())
            ->where('slug', $slug)
            ->firstOrFail()
            ->delete();

        return response()->noContent();
    }
}
