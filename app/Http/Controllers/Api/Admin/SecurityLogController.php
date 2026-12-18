<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Resources\Api\Admin\SecurityEventResource;
use App\Models\SecurityEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SecurityLogController extends BaseApiController
{
    // ─── GET /admin/security-log ──────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $admin = $request->user();

        $perPage = $this->resolvePerPage($request, 30, 100);

        $query = SecurityEvent::latest('created_at');

        if ($request->filled('level')) {
            $query->where('level', $request->input('level'));
        }

        if ($request->filled('event')) {
            $query->where('event', $request->input('event'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->input('user_id'));
        }

        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('message', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%")
                    ->orWhere('ip', 'like', "%{$term}%");
            });
        }

        if ($request->filled('from')) {
            $this->applyDateBound($query, '>=', (string) $request->input('from'));
        }

        if ($request->filled('to')) {
            $this->applyDateBound($query, '<=', (string) $request->input('to'));
        }

        $items = $query->paginate($perPage);

        return $this->paginated($items, SecurityEventResource::collection($items));
    }

    private function applyDateBound(Builder $query, string $operator, string $value): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $query->whereDate('created_at', $operator, $value);

            return;
        }

        $query->where('created_at', $operator, $value);
    }
}
