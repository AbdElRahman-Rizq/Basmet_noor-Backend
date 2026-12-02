<?php

use App\Http\Controllers\Api\V1\AssignSpecialistController;
use App\Http\Controllers\Api\V1\ConfirmWorkbookImportController;
use App\Http\Controllers\Api\V1\CreateAssessmentQuestionController;
use App\Http\Controllers\Api\V1\CreateBranchController;
use App\Http\Controllers\Api\V1\CreateCaseController;
use App\Http\Controllers\Api\V1\CreateCoAdminController;
use App\Http\Controllers\Api\V1\CreateFunctionalScaleController;
use App\Http\Controllers\Api\V1\CreateKnowledgeSourceController;
use App\Http\Controllers\Api\V1\CreateReinforcerController;
use App\Http\Controllers\Api\V1\CreateSpecialistController;
use App\Http\Controllers\Api\V1\DeactivateUserController;
use App\Http\Controllers\Api\V1\DeleteBranchController;
use App\Http\Controllers\Api\V1\ListAssessmentQuestionsController;
use App\Http\Controllers\Api\V1\ListBranchesController;
use App\Http\Controllers\Api\V1\ListCasesController;
use App\Http\Controllers\Api\V1\ListChildrenController;
use App\Http\Controllers\Api\V1\ListConsentTypesController;
use App\Http\Controllers\Api\V1\ListFunctionalScalesController;
use App\Http\Controllers\Api\V1\ListKnowledgeSourcesController;
use App\Http\Controllers\Api\V1\ListReinforcersController;
use App\Http\Controllers\Api\V1\ListSpecialistsController;
use App\Http\Controllers\Api\V1\LoginController;
use App\Http\Controllers\Api\V1\LogoutController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\PreviewWorkbookImportController;
use App\Http\Controllers\Api\V1\ReactivateUserController;
use App\Http\Controllers\Api\V1\RegisterChildController;
use App\Http\Controllers\Api\V1\ShowAssessmentQuestionController;
use App\Http\Controllers\Api\V1\ShowBranchController;
use App\Http\Controllers\Api\V1\ShowCaseController;
use App\Http\Controllers\Api\V1\ShowChildController;
use App\Http\Controllers\Api\V1\ShowFunctionalScaleController;
use App\Http\Controllers\Api\V1\ShowKnowledgeSourceController;
use App\Http\Controllers\Api\V1\ShowReinforcerController;
use App\Http\Controllers\Api\V1\UpdateAssessmentQuestionController;
use App\Http\Controllers\Api\V1\UpdateBranchController;
use App\Http\Controllers\Api\V1\UpdateCaseController;
use App\Http\Controllers\Api\V1\UpdateChildController;
use App\Http\Controllers\Api\V1\UpdateFunctionalScaleController;
use App\Http\Controllers\Api\V1\UpdateKnowledgeSourceController;
use App\Http\Controllers\Api\V1\UpdateReinforcerController;
use App\Http\Controllers\Api\V1\UpdateSpecialistController;
use App\Http\Controllers\Api\V1\UpdateUserPermissionsController;
use App\Http\Middleware\EnsureProvisionalLoginEnabled;
use App\Http\Middleware\EnsureUserIsActive;
use App\Models\AssessmentQuestion;
use App\Models\Branch;
use App\Models\CaseFile;
use App\Models\Child;
use App\Models\ConsentType;
use App\Models\FunctionalScale;
use App\Models\KnowledgeSource;
use App\Models\ReinforcerCatalog;
use App\Models\Specialist;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes (v1)
|--------------------------------------------------------------------------
|
| Registered with the `api/v1` prefix in bootstrap/app.php.
| No database access is allowed here before Gate C.
|
*/

Route::get('/health', function () {
    return ApiResponse::success([
        'status' => 'ok',
        'application' => 'basma-noor',
        'version' => '1.0.0',
    ], 'Service is healthy');
});

// PROVISIONAL pending P-32 — see docs/PENDING_REQUIREMENTS.md; identifier may change (email/mobile/both).
// The guard runs first and returns the standard 404 outside local/testing, so the
// endpoint is indistinguishable from a missing route in production (D-058).
Route::post('/login', LoginController::class)
    ->middleware([EnsureProvisionalLoginEnabled::class, 'throttle:login']);

// Every authenticated route also rejects inactive accounts (D-055), even when
// the request carries a token that was issued before deactivation.
Route::middleware(['auth:api', EnsureUserIsActive::class])->group(function () {
    Route::get('/me', MeController::class);
    Route::post('/logout', LogoutController::class);

    Route::middleware('can:createCoAdmin,'.User::class)
        ->post('/admins', CreateCoAdminController::class);

    Route::middleware('can:createSpecialist,'.User::class)
        ->post('/specialists', CreateSpecialistController::class);

    // Picker data for first assignment (T-3.13). Same permission and the same
    // eligibility scope as the assign endpoint, so both agree by construction.
    Route::middleware('can:viewAny,'.Specialist::class)
        ->get('/specialists', ListSpecialistsController::class);

    Route::middleware('can:updateSpecialist,specialist')
        ->patch('/specialists/{specialist}', UpdateSpecialistController::class);

    Route::middleware('can:deactivateUser,user')
        ->post('/users/{user}/deactivate', DeactivateUserController::class);

    Route::middleware('can:reactivateUser,user')
        ->post('/users/{user}/reactivate', ReactivateUserController::class);

    Route::middleware('can:manageUserPermissions,user')
        ->put('/users/{user}/permissions', UpdateUserPermissionsController::class);

    // Branches: soft delete only; names are unique among non-deleted rows.
    Route::middleware('can:viewAny,'.Branch::class)
        ->get('/branches', ListBranchesController::class);

    Route::middleware('can:create,'.Branch::class)
        ->post('/branches', CreateBranchController::class);

    Route::middleware('can:view,branch')
        ->get('/branches/{branch}', ShowBranchController::class);

    Route::middleware('can:update,branch')
        ->patch('/branches/{branch}', UpdateBranchController::class);

    Route::middleware('can:delete,branch')
        ->delete('/branches/{branch}', DeleteBranchController::class);

    // Knowledge sources: activation only, never deletion (D-024).
    Route::middleware('can:viewAny,'.KnowledgeSource::class)
        ->get('/knowledge-sources', ListKnowledgeSourcesController::class);

    Route::middleware('can:create,'.KnowledgeSource::class)
        ->post('/knowledge-sources', CreateKnowledgeSourceController::class);

    Route::middleware('can:view,knowledgeSource')
        ->get('/knowledge-sources/{knowledgeSource}', ShowKnowledgeSourceController::class);

    Route::middleware('can:update,knowledgeSource')
        ->patch('/knowledge-sources/{knowledgeSource}', UpdateKnowledgeSourceController::class);

    // Consent types: read-only list for child registration (D-050). No
    // create/update/delete in V1 — the wording is unapproved placeholder
    // text, so types are managed by seeder only.
    Route::middleware('can:viewAny,'.ConsentType::class)
        ->get('/consent-types', ListConsentTypesController::class);

    // Children: admin read scope only (T-3.10). The parent scope
    // (`children.view_own`) stays unused until parent authentication is
    // approved (P-01/P-32).
    Route::middleware('can:viewAny,'.Child::class)
        ->get('/children', ListChildrenController::class);

    Route::middleware('can:view,child')
        ->get('/children/{child}', ShowChildController::class);

    // Children: approved administrative edit (D-064). Only age, nationality,
    // and neighborhood are accepted; identity verification has its own future
    // key and the child code/sequence number are immutable.
    Route::middleware('can:update,child')
        ->patch('/children/{child}', UpdateChildController::class);

    // Children: registration optionally against an existing parent account
    // (D-057 allows no parent). Identity is never derived from a phone number
    // and the child/parent names are request-only.
    Route::middleware('can:create,'.Child::class)
        ->post('/children', RegisterChildController::class);

    // Cases: administrative creation only (T-3.12). The case is always
    // unassigned; assignment and status workflows are separate tasks (D-024).
    Route::middleware('can:create,'.CaseFile::class)
        ->post('/cases', CreateCaseController::class);

    // Cases: admin reads (T-3.12). Specialist scoping is added in T-3.15.
    Route::middleware('can:viewAny,'.CaseFile::class)
        ->get('/cases', ListCasesController::class);

    Route::middleware('can:viewAny,'.CaseFile::class)
        ->get('/cases/{case}', ShowCaseController::class);

    // Cases: branch-only administrative update. Assignment, child, and status
    // changes are rejected (D-024/D-054).
    Route::middleware('can:update,case')
        ->patch('/cases/{case}', UpdateCaseController::class);

    // Cases: first assignment only (T-3.13 / D2.10). Reassignment is not
    // implemented because it is undecided (D-054).
    Route::middleware('can:assignSpecialist,case')
        ->post('/cases/{case}/assign-specialist', AssignSpecialistController::class);

    // Workbook imports: preview only. The workbook is stored privately and is
    // never turned into domain data without a separate explicit confirmation.
    Route::middleware('can:create,'.Child::class)
        ->post('/imports/preview', PreviewWorkbookImportController::class);

    // Confirmation is a separate, explicit step. It re-parses the privately
    // stored workbook and writes everything in one transaction.
    Route::middleware('can:create,'.Child::class)
        ->post('/imports/{token}/confirm', ConfirmWorkbookImportController::class);

    // Assessment questions catalog (T-4.1): deactivation only, never deletion.
    Route::middleware('can:viewAny,'.AssessmentQuestion::class)
        ->get('/assessment-questions', ListAssessmentQuestionsController::class);

    Route::middleware('can:create,'.AssessmentQuestion::class)
        ->post('/assessment-questions', CreateAssessmentQuestionController::class);

    Route::middleware('can:view,question')
        ->get('/assessment-questions/{question}', ShowAssessmentQuestionController::class);

    Route::middleware('can:update,question')
        ->patch('/assessment-questions/{question}', UpdateAssessmentQuestionController::class);

    // Functional scales catalog (T-4.6): deactivation only in this batch.
    Route::middleware('can:viewAny,'.FunctionalScale::class)
        ->get('/functional-scales', ListFunctionalScalesController::class);

    Route::middleware('can:create,'.FunctionalScale::class)
        ->post('/functional-scales', CreateFunctionalScaleController::class);

    Route::middleware('can:view,scale')
        ->get('/functional-scales/{scale}', ShowFunctionalScaleController::class);

    Route::middleware('can:update,scale')
        ->patch('/functional-scales/{scale}', UpdateFunctionalScaleController::class);

    // Reinforcer catalog (T-4.4): deactivation only in this batch.
    Route::middleware('can:viewAny,'.ReinforcerCatalog::class)
        ->get('/reinforcers', ListReinforcersController::class);

    Route::middleware('can:create,'.ReinforcerCatalog::class)
        ->post('/reinforcers', CreateReinforcerController::class);

    Route::middleware('can:view,reinforcer')
        ->get('/reinforcers/{reinforcer}', ShowReinforcerController::class);

    Route::middleware('can:update,reinforcer')
        ->patch('/reinforcers/{reinforcer}', UpdateReinforcerController::class);
});
