<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\ConfirmWorkbookImportRequest;
use App\Import\ImportSessionStore;
use App\Import\WorkbookImportExecutor;
use App\Import\WorkbookPreviewService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Executes a workbook import only after an explicit confirmation.
 *
 * The workbook is re-parsed from its private temporary location under an
 * exclusive lock. Any ineligibility or write failure aborts the whole import
 * and deletes the temporary artifacts.
 */
final class ConfirmWorkbookImportController
{
    public function __invoke(
        ConfirmWorkbookImportRequest $request,
        string $token,
        ImportSessionStore $store,
        WorkbookPreviewService $preview,
        WorkbookImportExecutor $executor,
    ): JsonResponse {
        $session = $store->beginExecution($token, $request->user());

        try {
            $evaluation = $preview->evaluate(
                $store->workbookPath($session),
                $session->extension,
                $request->validated(),
                $session,
            );

            $result = $executor->execute($evaluation, $request->user(), $request);

            $store->completeExecution($session, $result->summary());

            return ApiResponse::success(
                $result->toArray(),
                'Workbook imported successfully',
                status: 201,
            );
        } catch (Throwable $exception) {
            $store->failExecution($session);

            throw $exception;
        }
    }
}
