<?php

namespace Modules\AI\app\Core\Engines;

use Modules\AI\app\Core\Contracts\AIEngineInterface;
use Modules\AI\app\Exceptions\AiProviderUnavailable;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\InvalidArgumentException;
use OpenAI\Exceptions\TransporterException;
use OpenAI\Exceptions\UnserializableResponse;
use OpenAI\Laravel\Exceptions\ApiKeyIsMissing;
use OpenAI\Laravel\Facades\OpenAI;


class OpenAIEngine implements AIEngineInterface
{
    public function boot(): void
    {
        // TODO: Implement boot() method.
    }

    public function core(#[\SensitiveParameter] $prompt, #[\SensitiveParameter] $imageUrl = null): string
    {
        $content = [['type' => 'text', 'text' => $prompt]];

        if (!empty($imageUrl)) {
            $content[] = [
                'type' => 'image_url',
                'image_url' => ['url' => $imageUrl],
            ];
        }

        try {
            $response = OpenAI::chat()->create([
                'model' => 'gpt-4o',
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => $content,
                    ],
                ],
                'temperature' => 0.3,
            ]);
        } catch (ErrorException $error) {
            $status = $error->getStatusCode();
            throw new AiProviderUnavailable(in_array($status, [401, 403], true) ? 'configuration' : 'provider', $status);
        } catch (ApiKeyIsMissing|InvalidArgumentException $error) {
            throw new AiProviderUnavailable('configuration');
        } catch (TransporterException|UnserializableResponse $error) {
            throw new AiProviderUnavailable('provider');
        }

        $text = $response->choices[0]->message->content ?? null;
        if (! is_string($text) || trim($text) === '') {
            throw new AiProviderUnavailable('provider');
        }

        return $text;
    }


}


