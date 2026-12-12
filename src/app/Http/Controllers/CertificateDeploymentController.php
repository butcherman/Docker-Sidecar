<?php

namespace App\Http\Controllers;

use App\Services\CertificateDeploymentManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CertificateDeploymentController extends Controller
{
    public function __invoke(
        Request $request,
        CertificateDeploymentManager $certificates,
    ): JsonResponse {
        $validated = $request->validate([
            'certificate' => ['required', 'string', 'max:65536'],
            'private_key' => ['required', 'string', 'max:65536'],
            'chain' => ['nullable', 'string', 'max:131072'],
        ]);

        $result = $certificates->install(
            certificate: $validated['certificate'],
            privateKey: $validated['private_key'],
            chain: $validated['chain'] ?? null,
        );

        return response()->json($result);
    }
}
