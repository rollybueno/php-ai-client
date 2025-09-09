<?php

declare(strict_types=1);

namespace WordPress\AiClient\ProviderImplementations\OpenAi;

use InvalidArgumentException;
use RuntimeException;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessagePartChannelEnum;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Models\TextToSpeechConversion\Contracts\TextToSpeechConversionModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

/**
 * Class for an OpenAI text-to-speech conversion model.
 *
 * @since 0.1.0
 */
class OpenAiTextToSpeechConversionModel extends AbstractApiBasedModel implements TextToSpeechConversionModelInterface
{
    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    public function convertTextToSpeechResult(array $prompt): GenerativeAiResult
    {
        if (empty($prompt)) {
            throw new InvalidArgumentException('Prompt cannot be empty.');
        }

        // Extract text from the prompt messages
        $text = $this->extractTextFromMessages($prompt);
        if (empty($text)) {
            throw new InvalidArgumentException('No text found in prompt messages.');
        }

        // Prepare the request data
        $requestData = [
            'model' => $this->metadata()->getId(),
            'input' => $text,
            'voice' => 'alloy', // Default voice, can be made configurable
            'response_format' => 'mp3', // Default format, can be made configurable
        ];

        // Add custom options if available
        $customOptions = $this->getCustomOptions();
        if (isset($customOptions['voice'])) {
            $requestData['voice'] = $customOptions['voice'];
        }
        if (isset($customOptions['response_format'])) {
            $requestData['response_format'] = $customOptions['response_format'];
        }
        if (isset($customOptions['speed'])) {
            $requestData['speed'] = $customOptions['speed'];
        }

        // Create and send the request
        $request = new Request(
            HttpMethodEnum::post(),
            'https://api.openai.com/v1/audio/speech',
            [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . ($this->getRequestAuthentication() instanceof ApiKeyRequestAuthentication ? $this->getRequestAuthentication()->getApiKey() : ''),
            ],
            $requestData
        );

        $response = $this->getHttpTransporter()->send($request);

        if (!$response->isSuccessful()) {
            throw new ResponseException(
                sprintf('OpenAI TTS API request failed: %s', $response->getBody()),
                $response->getStatusCode()
            );
        }

        // Get the audio data
        $audioData = $response->getBody();
        if (empty($audioData)) {
            throw new RuntimeException('Empty audio response from OpenAI TTS API.');
        }

        // Create a file object for the audio data
        $file = new File(
            $audioData,
            $this->getMimeType($requestData['response_format'])
        );

        // Create a message part with the audio file
        $messagePart = new MessagePart($file, MessagePartChannelEnum::content());
        $message = new Message(MessageRoleEnum::model(), [$messagePart]);

        // Create a candidate with the audio message
        $candidate = new Candidate($message, FinishReasonEnum::stop());

        // Create token usage (TTS doesn't use tokens, but we'll create a minimal one)
        $tokenUsage = new TokenUsage(0, 0, 0);

        // Create and return the result
        return new GenerativeAiResult(
            uniqid('tts_', true),
            [$candidate],
            $tokenUsage,
            $this->providerMetadata(),
            $this->metadata()
        );
    }

    /**
     * Extracts text content from an array of messages.
     *
     * @param array<Message> $messages Array of messages.
     * @return string Extracted text content.
     */
    private function extractTextFromMessages(array $messages): string
    {
        $text = '';
        foreach ($messages as $message) {
            if ($message->getRole()->isUser()) {
                $parts = $message->getParts();
                foreach ($parts as $part) {
                    if ($part->getText() !== null) {
                        $text .= $part->getText() . ' ';
                    }
                }
            }
        }
        return trim($text);
    }

    /**
     * Gets the MIME type for the given response format.
     *
     * @param string $format The response format.
     * @return string The MIME type.
     */
    private function getMimeType(string $format): string
    {
        return match ($format) {
            'mp3' => 'audio/mpeg',
            'opus' => 'audio/opus',
            'aac' => 'audio/aac',
            'flac' => 'audio/flac',
            'wav' => 'audio/wav',
            default => 'audio/mpeg',
        };
    }

    /**
     * Gets custom options from the model configuration.
     *
     * @return array<string, mixed> Custom options.
     */
    private function getCustomOptions(): array
    {
        $options = $this->metadata()->getSupportedOptions();
        $customOptions = [];
        
        foreach ($options as $option) {
            if ($option->getName()->isCustomOptions()) {
                $supportedValues = $option->getSupportedValues();
                if ($supportedValues !== null) {
                    $customOptions = array_merge($customOptions, $supportedValues);
                }
            }
        }
        
        return $customOptions;
    }
}
