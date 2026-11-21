<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\PreviewWorkbookImportRequest;
use App\Import\ImportSessionStore;
use App\Import\WorkbookPreviewService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Throwable;

final class PreviewWorkbookImportController
{
    public function __invoke(
        PreviewWorkbookImportRequest $request,
        ImportSessionStore $store,
        WorkbookPreviewService $preview,
    ): JsonResponse {
        $store->pruneExpired();

        $session = $store->create($request->file('file'), $request->user());

        try {
            $result = $preview->build(
                $store->workbookPath($session),
                $session->extension,
                $request->validated(),
                $session,
            );

            $store->markPreviewed($session, $result->summary());

            return ApiResponse::success(
                $result->toArray(),
                'Workbook preview generated successfully',
            );
        } catch (Throwable $exception) {
            $store->delete($session);

            throw $exception;
        }
    }
}
