<?php declare(strict_types=1);

namespace LaravelSmartOCR\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use LaravelSmartOCR\Models\AgentReview;

class AgentReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AgentReview::query();

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($type = $request->query('document_type')) {
            $query->forType($type);
        }

        $reviews = $query->oldest()->paginate(
            (int) $request->query('per_page', 20)
        );

        return response()->json($reviews);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(AgentReview::findOrFail($id));
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $review = AgentReview::findOrFail($id);

        if (! $review->isPending()) {
            return response()->json(['error' => 'Review is already resolved.'], 409);
        }

        $review->approve(
            reviewerId: $request->input('reviewer_id'),
            notes:      $request->input('notes'),
        );

        return response()->json($review);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $review = AgentReview::findOrFail($id);

        if (! $review->isPending()) {
            return response()->json(['error' => 'Review is already resolved.'], 409);
        }

        $review->reject(
            reviewerId: $request->input('reviewer_id'),
            notes:      $request->input('notes'),
        );

        return response()->json($review);
    }
}
