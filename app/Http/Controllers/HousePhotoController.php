<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Audit\AuditLogger;
use App\Models\Building;
use App\Models\HouseRequest;
use App\Models\StairwellLogEntry;
use App\Models\User;
use App\Services\House\HousePhotoStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /b/{building}/files/house-photos/{type}/{id} — 5-minute signed URL (route middleware) + policy `viewPhoto`:
 * the reporter, building_admin and the elder of the stairwell; for a found / lost item whose photo staff approved,
 * also the residents of that stairwell. A row of another building is invisible through the building scope (404).
 * Staff viewing someone else's private photo is audit-logged. Streams the re-encoded JPEG with no-store.
 */
final class HousePhotoController
{
    public function __invoke(Request $request, Building $building, string $type, string $id): Response
    {
        /** @var User $user */
        $user = $request->user();

        $model = match ($type) {
            'requests' => HouseRequest::query()->findOrFail($id),
            'log' => StairwellLogEntry::query()->findOrFail($id),
            default => abort(404),
        };
        Gate::forUser($user)->authorize('viewPhoto', $model);
        $path = (string) $model->photo_path;
        abort_unless(HousePhotoStore::disk()->exists($path), 404);

        $own = $model->created_by_user_id !== null && (int) $model->created_by_user_id === (int) $user->id;
        $public = $model instanceof StairwellLogEntry && $model->photo_public;
        if (! $own && ! $public) {
            AuditLogger::record('house_photo.view', $model, $model->created_by_user_id !== null ? [(int) $model->created_by_user_id] : []);
        }

        return response((string) HousePhotoStore::disk()->get($path), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="photo.jpg"',
        ]);
    }
}
