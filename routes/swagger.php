<?php

use App\Http\Middleware\EnsureApiDocsEnabled;
use App\Services\OpenApiDocumentService;
use Illuminate\Support\Facades\Route;

Route::get('/swagger.json', function (OpenApiDocumentService $documents) {
    return response()->json($documents->document());
})->middleware(EnsureApiDocsEnabled::class)->name('api.swagger.json');
