<?php declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LaravelSmartOCR\Http\Controllers\AgentReviewController;

// ⚠️  SECURITY: These routes are unauthenticated by default.
// Set smart-ocr.agent.review.route_middleware in your application config to
// protect them, e.g. ['auth:sanctum'] or ['auth', 'can:manage-reviews'].
$middleware = config('smart-ocr.agent.review.route_middleware', []);

Route::middleware($middleware)
    ->prefix('smart-ocr/agent-reviews')
    ->group(function () {
        Route::get('/',                    [AgentReviewController::class, 'index']);
        Route::get('/{id}',               [AgentReviewController::class, 'show']);
        Route::post('/{id}/approve',      [AgentReviewController::class, 'approve']);
        Route::post('/{id}/reject',       [AgentReviewController::class, 'reject']);
    });
