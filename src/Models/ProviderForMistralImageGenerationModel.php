<?php

declare(strict_types=1);

namespace SaarniLauri\AiProviderForMistral\Models;

use SaarniLauri\AiProviderForMistral\Metadata\ProviderForMistralModelMetadataDirectory;
use SaarniLauri\AiProviderForMistral\Provider\ProviderForMistral;
use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\ImageGeneration\Contracts\ImageGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

/**
 * Class for image generation models used by the provider for Mistral.
 *
 * Mistral image generation is powered by the built-in `image_generation` tool.
 * The generation process follows two steps:
 * 1. Start a conversation with the user's prompt. It carries the model, instructions and
 *    `image_generation` tool itself, or uses a pre-existing agent when one is configured.
 * 2. Download the generated images.
 *
 * The documented response holds `tool_file` chunks whose `file_id` is downloaded
 * from the Mistral Files API. The live API currently returns a signed image URL
 * in the `image_generation` tool execution entry instead, so both are supported.
 *
 * By default no agent is created: the conversation runs on the model returned by
 * {@see resolveAgentModel()}. Mistral has deprecated the Agents API v1, and some
 * organizations can no longer create agents.
 * To use a pre-existing agent, set the {@see CUSTOM_OPTION_AGENT_ID} custom option.
 *
 * @since 0.4.0
 * @since n.e.x.t Starts the conversation without creating an agent.
 *
 * @phpstan-type ToolFileChunkData array{type: string, file_id?: string, file_name?: string, file_type?: string}
 * @phpstan-type ContentChunkData array{
 *     type?: string, text?: string, file_id?: string, file_name?: string, file_type?: string, ...
 * }
 * @phpstan-type OutputData array{
 *     type?: string, name?: string, info?: array<string, mixed>, content?: string|list<ContentChunkData>, ...
 * }
 * @phpstan-type ConversationResponseData array{conversation_id?: string, outputs?: list<OutputData>}
 * @phpstan-type AgentResponseData array{id?: string}
 */
class ProviderForMistralImageGenerationModel extends AbstractApiBasedModel implements ImageGenerationModelInterface
{
    /**
     * Custom option key for providing a pre-existing Mistral agent ID.
     *
     * When this option is set the conversation request uses the provided agent
     * instead of sending the model, instructions and tool itself.
     *
     * @since 0.4.0
     *
     * @var string
     */
    public const CUSTOM_OPTION_AGENT_ID = 'agent_id';

    /**
     * Instructions for the image generation conversation.
     *
     * Sent with the conversation request, and with the agent created by {@see createAgent()}.
     * Without instructions the model sometimes answers in text (for example by asking
     * whether it should generate the image) instead of calling the tool. The tool call
     * cannot be forced with `tool_choice`, as Mistral rejects `required` for built-in tools.
     *
     * @since 1.2.1
     * @since n.e.x.t Also sent with the conversation request.
     *
     * @var string
     */
    public const AGENT_INSTRUCTIONS = 'You generate images. Always call the image generation tool, using the '
        . 'user input as the image description. Never ask follow-up questions or reply without an image.';

    /**
     * {@inheritDoc}
     *
     * @since 0.4.0
     */
    public function generateImageResult(array $prompt): GenerativeAiResult
    {
        $httpTransporter = $this->getHttpTransporter();

        // Step 1: Send the conversation request to generate the image.
        $conversationRequest = new Request(
            HttpMethodEnum::POST(),
            ProviderForMistral::url('conversations'),
            ['Content-Type' => 'application/json'],
            $this->prepareConversationParams($this->preparePromptParam($prompt)),
            $this->getRequestOptions()
        );

        $conversationRequest = $this->getRequestAuthentication()->authenticateRequest($conversationRequest);
        $conversationResponse = $httpTransporter->send($conversationRequest);
        ResponseUtil::throwIfNotSuccessful($conversationResponse);

        // Step 2: Extract the generated images from the conversation response and download each one.
        $fileIds = $this->parseFileIds($conversationResponse);
        $imageUrls = $fileIds === [] ? $this->parseImageUrls($conversationResponse) : [];

        if ($fileIds === [] && $imageUrls === []) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw ResponseException::fromInvalidData(
                $this->providerMetadata()->getName(),
                'outputs',
                $this->buildNoImageMessage($conversationResponse)
            );
        }

        $candidates = [];
        foreach ($fileIds as $fileId) {
            $imageRequest = new Request(
                HttpMethodEnum::GET(),
                ProviderForMistral::url('files/' . $fileId . '/content'),
                ['Accept' => 'application/octet-stream'],
                null,
                $this->getRequestOptions()
            );

            $imageRequest = $this->getRequestAuthentication()->authenticateRequest($imageRequest);
            $imageResponse = $httpTransporter->send($imageRequest);
            ResponseUtil::throwIfNotSuccessful($imageResponse);

            $candidates[] = $this->parseImageResponseToCandidate($imageResponse, 'files/' . $fileId . '/content');
        }

        foreach ($imageUrls as $imageUrl) {
            // The URL is pre-signed, and the storage host rejects requests carrying the Mistral API key.
            $imageRequest = new Request(
                HttpMethodEnum::GET(),
                $imageUrl,
                ['Accept' => 'image/*'],
                null,
                $this->getRequestOptions()
            );

            $imageResponse = $httpTransporter->send($imageRequest);
            ResponseUtil::throwIfNotSuccessful($imageResponse);

            $candidates[] = $this->parseImageResponseToCandidate($imageResponse, 'image url');
        }

        /** @var ConversationResponseData|null $conversationData */
        $conversationData = $conversationResponse->getData();
        $resultId = isset($conversationData['conversation_id']) && is_string($conversationData['conversation_id'])
            ? $conversationData['conversation_id']
            : '';

        return new GenerativeAiResult(
            $resultId,
            $candidates,
            new TokenUsage(0, 0, 0),
            $this->providerMetadata(),
            $this->metadata(),
            []
        );
    }

    /**
     * Prepares the body of the conversation request.
     *
     * Uses the agent from the {@see CUSTOM_OPTION_AGENT_ID} custom option when set.
     * Otherwise the request carries the model, instructions and `image_generation` tool
     * itself, so no agent has to be created. The conversation is not stored, as it is
     * never continued.
     *
     * @since n.e.x.t
     *
     * @param string $promptText The prompt text.
     * @return array<string, mixed> The request body.
     */
    protected function prepareConversationParams(string $promptText): array
    {
        $customOptions = $this->getConfig()->getCustomOptions();
        if (
            isset($customOptions[self::CUSTOM_OPTION_AGENT_ID])
            && is_string($customOptions[self::CUSTOM_OPTION_AGENT_ID])
            && $customOptions[self::CUSTOM_OPTION_AGENT_ID] !== ''
        ) {
            $params = ['agent_id' => $customOptions[self::CUSTOM_OPTION_AGENT_ID]];
        } else {
            $params = [
                'model'        => $this->resolveAgentModel(),
                'instructions' => self::AGENT_INSTRUCTIONS,
                'tools'        => [['type' => 'image_generation']],
                'store'        => false,
            ];
        }

        $params['inputs'] = $promptText;
        $params['stream'] = false;

        return $params;
    }

    /**
     * Resolves the Mistral agent ID to use for image generation.
     *
     * Returns the value of the {@see CUSTOM_OPTION_AGENT_ID} custom option when set.
     * Otherwise creates a new temporary agent via the Mistral Agents API.
     *
     * @since 0.4.0
     * @deprecated n.e.x.t No longer used: the conversation runs without an agent.
     *             See {@see prepareConversationParams()}.
     *
     * @return string The agent ID.
     */
    protected function resolveAgentId(): string
    {
        $customOptions = $this->getConfig()->getCustomOptions();
        if (
            isset($customOptions[self::CUSTOM_OPTION_AGENT_ID])
            && is_string($customOptions[self::CUSTOM_OPTION_AGENT_ID])
            && $customOptions[self::CUSTOM_OPTION_AGENT_ID] !== ''
        ) {
            return $customOptions[self::CUSTOM_OPTION_AGENT_ID];
        }

        return $this->createAgent();
    }

    /**
     * Creates a new Mistral agent with the `image_generation` tool.
     *
     * The agent runs on the model returned by {@see resolveAgentModel()}.
     *
     * @since 0.4.0
     * @since 1.3.2 The agent runs on the model returned by {@see resolveAgentModel()}.
     * @deprecated n.e.x.t No longer used: Mistral has deprecated the Agents API v1. See
     *             {@see prepareConversationParams()}.
     *
     * @return string The ID of the newly created agent.
     * @throws ResponseException If the agent could not be created or the response is malformed.
     */
    protected function createAgent(): string
    {
        $agentRequest = new Request(
            HttpMethodEnum::POST(),
            ProviderForMistral::url('agents'),
            ['Content-Type' => 'application/json'],
            [
                'name'         => 'image-generation-agent',
                'model'        => $this->resolveAgentModel(),
                'instructions' => self::AGENT_INSTRUCTIONS,
                'tools'        => [['type' => 'image_generation']],
            ],
            $this->getRequestOptions()
        );

        $agentRequest = $this->getRequestAuthentication()->authenticateRequest($agentRequest);
        $agentResponse = $this->getHttpTransporter()->send($agentRequest);
        ResponseUtil::throwIfNotSuccessful($agentResponse);

        /** @var AgentResponseData|null $agentData */
        $agentData = $agentResponse->getData();
        if (!isset($agentData['id']) || !is_string($agentData['id']) || $agentData['id'] === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw ResponseException::fromMissingData($this->providerMetadata()->getName(), 'agent id');
        }

        return $agentData['id'];
    }

    /**
     * Resolves the Mistral model the image generation agent runs on.
     *
     * Uses the `agent_model` of the model's entry in
     * {@see ProviderForMistralModelMetadataDirectory::IMAGE_GENERATION_MODELS},
     * and the model ID itself for models without an entry.
     *
     * @since 1.3.2
     *
     * @return string The Mistral model ID.
     */
    protected function resolveAgentModel(): string
    {
        $modelId = $this->metadata()->getId();
        $agentModel = ProviderForMistralModelMetadataDirectory::IMAGE_GENERATION_MODELS[$modelId]['agent_model']
            ?? $modelId;

        if (function_exists('apply_filters')) {
            /**
             * Filters the Mistral model that the image generation agent runs on.
             *
             * Mistral retires dated models, so this lets sites switch to another model
             * that supports the `image_generation` tool without waiting for a plugin update.
             *
             * @since 1.3.2
             *
             * @param string $agentModel The Mistral model ID. Default `mistral-medium-latest`.
             * @param string $modelId    The image generation model ID.
             */
            $filteredAgentModel = apply_filters(
                'ai_provider_for_mistral_image_generation_agent_model',
                $agentModel,
                $modelId
            );
            if (is_string($filteredAgentModel) && $filteredAgentModel !== '') {
                $agentModel = $filteredAgentModel;
            }
        }

        return $agentModel;
    }

    /**
     * Prepares the text prompt from the given messages.
     *
     * Only a single user message with a text part is accepted, matching the
     * constraints of the Mistral Conversations API.
     *
     * @since 0.4.0
     *
     * @param list<Message> $messages The messages to extract the prompt from.
     * @return string The extracted prompt text.
     * @throws InvalidArgumentException If the messages are not a single user message with text.
     */
    protected function preparePromptParam(array $messages): string
    {
        if (count($messages) !== 1) {
            throw new InvalidArgumentException(
                'The API requires a single user message as prompt.'
            );
        }

        $message = $messages[0];
        if (!$message->getRole()->isUser()) {
            throw new InvalidArgumentException(
                'The API requires a user message as prompt.'
            );
        }

        $text = null;
        foreach ($message->getParts() as $part) {
            $text = $part->getText();
            if ($text !== null) {
                break;
            }
        }

        if ($text === null) {
            throw new InvalidArgumentException(
                'The API requires a single text message part as prompt.'
            );
        }

        return $text;
    }

    /**
     * Extracts generated image file IDs from the conversation response.
     *
     * Scans all output entries for `tool_file` content chunks and collects
     * their `file_id` values.
     *
     * @since 0.4.0
     * @since 1.2.1 Returns an empty list instead of throwing when no file IDs are found.
     *
     * @param Response $response The Conversations API response.
     * @return list<string> The file IDs of the generated images.
     * @throws ResponseException If the response has no outputs.
     */
    protected function parseFileIds(Response $response): array
    {
        /** @var ConversationResponseData|null $responseData */
        $responseData = $response->getData();

        if (!isset($responseData['outputs']) || !is_array($responseData['outputs'])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw ResponseException::fromMissingData($this->providerMetadata()->getName(), 'outputs');
        }

        $fileIds = [];
        foreach ($responseData['outputs'] as $output) {
            if (!is_array($output) || !isset($output['content']) || !is_array($output['content'])) {
                continue;
            }
            foreach ($output['content'] as $chunk) {
                if (
                    is_array($chunk)
                    && isset($chunk['type'])
                    && $chunk['type'] === 'tool_file'
                    && isset($chunk['file_id'])
                    && is_string($chunk['file_id'])
                    && $chunk['file_id'] !== ''
                ) {
                    $fileIds[] = $chunk['file_id'];
                }
            }
        }

        return $fileIds;
    }

    /**
     * Extracts generated image URLs from the conversation response.
     *
     * Scans `tool.execution` entries of the `image_generation` tool, whose
     * `info.result` is a JSON string such as `{"url": "https://..."}`.
     *
     * @since 1.2.1
     *
     * @param Response $response The Conversations API response.
     * @return list<string> The URLs of the generated images.
     */
    protected function parseImageUrls(Response $response): array
    {
        /** @var ConversationResponseData|null $responseData */
        $responseData = $response->getData();
        if (!isset($responseData['outputs']) || !is_array($responseData['outputs'])) {
            return [];
        }

        $imageUrls = [];
        foreach ($responseData['outputs'] as $output) {
            if (
                !is_array($output)
                || ($output['type'] ?? null) !== 'tool.execution'
                || ($output['name'] ?? null) !== 'image_generation'
                || !isset($output['info']['result'])
                || !is_string($output['info']['result'])
            ) {
                continue;
            }

            $result = json_decode($output['info']['result'], true);
            if (
                is_array($result)
                && isset($result['url'])
                && is_string($result['url'])
                && str_starts_with($result['url'], 'https://')
            ) {
                $imageUrls[] = $result['url'];
            }
        }

        return $imageUrls;
    }

    /**
     * Builds the error message for a conversation response that contains no generated image.
     *
     * Includes the agent's text reply, which usually explains why no image was generated.
     *
     * @since 1.2.1
     *
     * @param Response $response The Conversations API response.
     * @return string The error message.
     */
    protected function buildNoImageMessage(Response $response): string
    {
        /** @var ConversationResponseData|null $responseData */
        $responseData = $response->getData();

        $texts = [];
        foreach ($responseData['outputs'] ?? [] as $output) {
            if (!is_array($output) || ($output['type'] ?? null) !== 'message.output') {
                continue;
            }

            $content = $output['content'] ?? null;
            if (is_string($content)) {
                $texts[] = $content;
                continue;
            }
            if (!is_array($content)) {
                continue;
            }
            foreach ($content as $chunk) {
                if (is_array($chunk) && ($chunk['type'] ?? null) === 'text' && isset($chunk['text'])) {
                    $texts[] = (string) $chunk['text'];
                }
            }
        }

        $message = 'The response does not contain a generated image.';
        $text = trim(implode(' ', $texts));
        if ($text !== '') {
            $message .= ' The agent replied: ' . $text;
        }

        return $message;
    }

    /**
     * Converts a downloaded image response into a result Candidate.
     *
     * The raw binary image data is base64-encoded and wrapped in an inline
     * {@see File} object.
     *
     * @since 0.4.0
     * @since 1.2.1 Takes the image source instead of the file ID, and detects the MIME type.
     *
     * @param Response $imageResponse The response from the image download.
     * @param string   $source        The image source (used in error messages).
     * @return Candidate The parsed candidate containing the inline image file.
     * @throws ResponseException If the image response body is empty.
     */
    protected function parseImageResponseToCandidate(Response $imageResponse, string $source): Candidate
    {
        $binaryData = $imageResponse->getBody();
        if ($binaryData === null || $binaryData === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw ResponseException::fromInvalidData(
                $this->providerMetadata()->getName(),
                $source,
                'The image response body was empty.'
            );
        }

        $base64Data = base64_encode($binaryData);
        $imageFile = new File($base64Data, $this->detectImageMimeType($imageResponse, $binaryData));
        $parts = [new MessagePart($imageFile)];
        $message = new Message(MessageRoleEnum::model(), $parts);

        return new Candidate($message, FinishReasonEnum::stop());
    }

    /**
     * Detects the MIME type of a downloaded image.
     *
     * The image bytes are checked first, as both download sources may answer with
     * `application/octet-stream`. Falls back to an `image/*` Content-Type header, then to PNG.
     *
     * @since 1.2.1
     *
     * @param Response $imageResponse The response from the image download.
     * @param string   $binaryData    The raw image data.
     * @return string The image MIME type.
     */
    protected function detectImageMimeType(Response $imageResponse, string $binaryData): string
    {
        if (str_starts_with($binaryData, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (str_starts_with($binaryData, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($binaryData, 'RIFF') && substr($binaryData, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        $contentType = $imageResponse->getHeaderAsString('Content-Type');
        if ($contentType !== null) {
            $mimeType = strtolower(trim(explode(';', $contentType)[0]));
            if (str_starts_with($mimeType, 'image/')) {
                return $mimeType;
            }
        }

        return 'image/png';
    }
}
