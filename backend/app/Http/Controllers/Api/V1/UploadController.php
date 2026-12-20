<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * POST /api/v1/uploads — el panel sube una foto o un video y recibe una URL pública
 * para mandarla a `channels/{id}/publications`. Instagram solo acepta fotos JPEG.
 */
class UploadController extends Controller
{
    public const MAX_KB = 51200;

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:jpg,jpeg,mp4,mov', 'max:' . self::MAX_KB],
        ], [
            'file.mimes' => 'Instagram acepta fotos JPEG y videos MP4 o MOV.',
            'file.max' => 'El archivo puede pesar hasta 50 MB.',
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension()) === 'mov' ? 'mov' : $file->extension();
        $path = $file->storeAs(
            'uploads/' . $request->user()->workspace_id,
            Str::uuid() . '.' . $ext,
            'public',
        );

        return response()->json([
            'url' => Storage::disk('public')->url($path),
            'type' => str_starts_with((string) $file->getMimeType(), 'video/') ? 'video' : 'image',
        ], 201);
    }
}
