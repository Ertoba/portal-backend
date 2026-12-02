<?php

namespace Modules\AI\app\Exceptions;

use App\Support\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** A provider failure is not a failure of the vendor's MILI session. */
final class AiProviderUnavailable extends RuntimeException
{
    public function __construct(public readonly string $kind, public readonly ?int $providerStatus = null)
    {
        // Never retain the SDK exception as "previous": it may contain the API
        // key, prompt, transport headers or the complete provider response.
        parent::__construct('AI service is temporarily unavailable.');
    }

    public function report(): bool
    {
        Log::warning('AI provider request failed', [
            'kind' => $this->kind,
            'provider_status' => $this->providerStatus,
        ]);

        return true;
    }

    public function render(Request $request): JsonResponse
    {
        $code = $this->kind === 'configuration' ? 'ai_configuration_unavailable' : 'ai_provider_unavailable';
        $message = $this->kind === 'configuration'
            ? translate('AI service configuration needs administrator attention. Please try again later.')
            : translate('AI service is temporarily unavailable. Please try again later.');

        return response()->json(ApiEnvelope::make(
            ApiEnvelope::configForStatus(503),
            null,
            ApiEnvelope::singleError($code, $message)
        ), 503);
    }
}
