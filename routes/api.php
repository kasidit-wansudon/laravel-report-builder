<?php

use Illuminate\Support\Facades\Route;
use OakStack\LaravelReportBuilder\Http\ExportController;
use OakStack\LaravelReportBuilder\Http\ReportController;

Route::get('/', [ReportController::class, 'index']);
Route::post('/', [ReportController::class, 'store']);
Route::get('exports/{id}', [ExportController::class, 'show'])->whereUuid('id');
Route::get('exports/{id}/download', [ExportController::class, 'download'])->whereUuid('id');
Route::get('{slug}', [ReportController::class, 'show']);
Route::delete('{slug}', [ReportController::class, 'destroy']);
Route::post('{slug}/export', [ExportController::class, 'store']);
