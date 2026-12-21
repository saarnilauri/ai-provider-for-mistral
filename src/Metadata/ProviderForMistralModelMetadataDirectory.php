<?php

declare(strict_types=1);

namespace SaarniLauri\AiProviderForMistral\Metadata;

use SaarniLauri\AiProviderForMistral\Provider\ProviderForMistral;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleModelMetadataDirectory;

/**
 * Class for the model metadata directory used by the provider for Mistral.
 *
 * @since 0.1.0
 *
 * @phpstan-type ModelCapabilities array{
 *     completion_chat?: bool,
 *     function_calling?: bool,
 *     vision?: bool,
 *     audio_speech?: bool
 * }
 * @phpstan-type ModelData array{
 *     id: string,
 *     name?: string|null,
 *     description?: string|null,
 *     capabilities?: ModelCapabilities
 * }
 * @phpstan-type ModelsResponseData array{
 *     data?: list<ModelData>
 * }|list<ModelData>
 */
class ProviderForMistralModelMetadataDirectory extends AbstractOpenAiCompatibleModelMetadataDirectory
{
    /**
     * Image generation models, registered on top of the models returned by the Mistral models API.
     *
     * Mistral generates images with the `image_generation` agent tool, which runs on a chat
     * model. The IDs here are the provider's own, so that they do not replace the chat entry
     * of the model the agent runs on, and `agent_model` is the Mistral model the agent uses.
     * It is a `-latest` alias, so a retired dated model does not break image generation.
     *
     * @since 1.3.2
     *
     * @var array<string, array{name: string, agent_model: string}>
     */
    public const IMAGE_GENERATION_MODELS = [
        'mistral-medium-image-generation' => [
            'name'        => 'Mistral Medium (Image Generation)',
            'agent_model' => 'mistral-medium-latest',
        ],
    ];

    /**
     * Embedding model IDs that accept the `output_dimension` parameter.
     *
     * The models API reports nothing about this, and asking for a shortened vector from
     * a model without the feature is a 400. Only the models listed here declare support
     * for the dimensions option, which keeps that request off the models that answer it
     * with an error: model resolution passes over them and settles on one of these.
     *
     * @since 1.4.0
     *
     * @var list<string>
     */
    private const KNOWN_TRUNCATABLE_EMBEDDING_MODELS = [
        'codestral-embed',
        'codestral-embed-2505',
    ];

    /**
     * {@inheritDoc}
     *
     * Extends the base implementation to add the {@see IMAGE_GENERATION_MODELS} entries,
     * as the Mistral models API does not list image generation models. Re-sorts the
     * resulting map after the merge so the added entries land in the correct position
     * relative to their peers. A regional endpoint cannot generate images, so there the
     * entries are left out and model resolution does not settle on a model that would fail.
     *
     * @since 0.4.0
     * @since 1.3.2 Adds the entries of {@see IMAGE_GENERATION_MODELS}.
     * @since n.e.x.t Leaves the entries of {@see IMAGE_GENERATION_MODELS} out on a regional endpoint.
     */
    protected function sendListModelsRequest(): array
    {
        $modelsMap = parent::sendListModelsRequest();

        if (!ProviderForMistral::supportsImageGeneration()) {
            return $modelsMap;
        }

        $imageOptions = [
            new SupportedOption(OptionEnum::inputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::image()]]),
            new SupportedOption(OptionEnum::outputFileType()),
            new SupportedOption(OptionEnum::customOptions()),
        ];

        foreach (self::IMAGE_GENERATION_MODELS as $modelId => $imageModel) {
            $modelsMap[$modelId] = new ModelMetadata(
                $modelId,
                $imageModel['name'],
                [CapabilityEnum::imageGeneration()],
                $imageOptions
            );
        }

        // Re-sort so the added image generation entries sit in the right place in the sorted list.
        $modelsList = array_values($modelsMap);
        usort($modelsList, [$this, 'modelSortCallback']);

        $resortedMap = [];
        foreach ($modelsList as $model) {
            $resortedMap[$model->getId()] = $model;
        }

        return $resortedMap;
    }

    /**
     * Determines whether a model that reports no chat capability generates embeddings.
     *
     * Mistral's models API reports every capability as false for its embedding models, so
     * they are recognised by ID. Callers check this only for models without chat support,
     * which keeps a chat model that happens to carry "embed" in its ID out of the way.
     *
     * The capability is withheld on an AI client without embedding support, so that the
     * embedding model class is never loaded where it could not be.
     *
     * @since 1.4.0
     *
     * @param string $modelId The model ID.
     * @return bool True if the model generates embeddings and the client can use them.
     */
    private static function supportsEmbeddingGeneration(string $modelId): bool
    {
        if (!ProviderForMistral::supportsEmbeddingGeneration()) {
            return false;
        }

        return strpos($modelId, 'embed') !== false;
    }

    /**
     * Builds the metadata for an embedding generation model.
     *
     * @since 1.4.0
     *
     * @param string $modelId The model ID.
     * @param string $modelName The model display name.
     * @return ModelMetadata The embedding model metadata.
     */
    private static function createEmbeddingModelMetadata(string $modelId, string $modelName): ModelMetadata
    {
        $options = [
            new SupportedOption(OptionEnum::inputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::customOptions()),
        ];

        if (in_array($modelId, self::KNOWN_TRUNCATABLE_EMBEDDING_MODELS, true)) {
            $options[] = new SupportedOption(OptionEnum::dimensions());
        }

        return new ModelMetadata(
            $modelId,
            $modelName,
            [CapabilityEnum::embeddingGeneration()],
            $options
        );
    }

    /**
     * {@inheritDoc}
     *
     * Adds the plugin version, so that after a plugin update the model list is not served
     * from a cache filled by the previous version, for example one listing a retired model.
     * Adds the region too, as each regional endpoint lists only the models hosted there.
     *
     * @since 1.3.2
     * @since n.e.x.t Adds the region of a regional endpoint.
     */
    protected function getBaseCacheKey(): string
    {
        $cacheKey = parent::getBaseCacheKey() . '_' . ProviderForMistral::VERSION;

        $region = ProviderForMistral::region();
        if ($region !== null) {
            $cacheKey .= '_' . $region;
        }

        return $cacheKey;
    }

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected function createRequest(HttpMethodEnum $method, string $path, array $headers = [], $data = null): Request
    {
        return new Request(
            $method,
            ProviderForMistral::url($path),
            $headers,
            $data
        );
    }

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     * @since n.e.x.t Names a model by its ID when another model in the response has the same name.
     */
    protected function parseResponseToModelMetadataList(Response $response): array
    {
        /** @var ModelsResponseData $responseData */
        $responseData = $response->getData();

        $modelsData = null;
        if (is_array($responseData) && isset($responseData['data']) && is_array($responseData['data'])) {
            $modelsData = $responseData['data'];
        } elseif (is_array($responseData) && array_is_list($responseData)) {
            $modelsData = $responseData;
        }

        if ($modelsData === null || $modelsData === []) {
            throw ResponseException::fromMissingData('Mistral', 'data');
        }

        $baseOptions = [
            new SupportedOption(OptionEnum::systemInstruction()),
            new SupportedOption(OptionEnum::candidateCount()),
            new SupportedOption(OptionEnum::maxTokens()),
            new SupportedOption(OptionEnum::temperature()),
            new SupportedOption(OptionEnum::topP()),
            new SupportedOption(OptionEnum::stopSequences()),
            new SupportedOption(OptionEnum::presencePenalty()),
            new SupportedOption(OptionEnum::frequencyPenalty()),
            new SupportedOption(OptionEnum::outputMimeType(), ['text/plain', 'application/json']),
            new SupportedOption(OptionEnum::outputSchema()),
            new SupportedOption(OptionEnum::customOptions()),
        ];

        $textOnlyOptions = array_merge($baseOptions, [
            new SupportedOption(
                OptionEnum::inputModalities(),
                [
                    [ModalityEnum::text()],
                    [ModalityEnum::text(), ModalityEnum::document()],
                ]
            ),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::text()]]),
        ]);

        $visionOptions = array_merge($baseOptions, [
            new SupportedOption(
                OptionEnum::inputModalities(),
                [
                    [ModalityEnum::text()],
                    [ModalityEnum::text(), ModalityEnum::image()],
                    [ModalityEnum::text(), ModalityEnum::document()],
                    [ModalityEnum::text(), ModalityEnum::image(), ModalityEnum::document()],
                ]
            ),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::text()]]),
        ]);

        $audioOptions = array_merge($baseOptions, [
            new SupportedOption(
                OptionEnum::inputModalities(),
                [
                    [ModalityEnum::text()],
                    [ModalityEnum::text(), ModalityEnum::audio()],
                    [ModalityEnum::text(), ModalityEnum::document()],
                ]
            ),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::text()]]),
        ]);

        $speechOptions = [
            new SupportedOption(
                OptionEnum::inputModalities(),
                [
                    [ModalityEnum::text()],
                    [ModalityEnum::text(), ModalityEnum::audio()],
                ]
            ),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::audio()]]),
            new SupportedOption(OptionEnum::outputSpeechVoice()),
            new SupportedOption(
                OptionEnum::outputMimeType(),
                ['audio/mpeg', 'audio/wav', 'audio/flac', 'audio/ogg', 'audio/pcm']
            ),
            new SupportedOption(OptionEnum::outputFileType()),
            new SupportedOption(OptionEnum::customOptions()),
        ];

        /** @var list<ModelData> $modelsData */
        $nameCounts = self::countModelNames($modelsData);

        $models = array_values(
            array_map(
                static function (array $modelData) use (
                    $textOnlyOptions,
                    $visionOptions,
                    $audioOptions,
                    $speechOptions,
                    $nameCounts
                ): ModelMetadata {
                    $modelId = $modelData['id'];
                    $modelName = self::modelDisplayName($modelData, $nameCounts);

                    $capabilityData = $modelData['capabilities'] ?? [];

                    // Text-to-speech models (Voxtral TTS) are flagged with `audio_speech` and do not support chat.
                    if ($capabilityData['audio_speech'] ?? false) {
                        return new ModelMetadata(
                            $modelId,
                            $modelName,
                            [
                                CapabilityEnum::textToSpeechConversion(),
                                CapabilityEnum::speechGeneration(),
                            ],
                            $speechOptions
                        );
                    }

                    $supportsChat = $capabilityData['completion_chat'] ?? false;
                    $supportsFunctionCalling = $capabilityData['function_calling'] ?? false;
                    $supportsVision = $capabilityData['vision'] ?? false;
                    // Mistral's /v1/models response does not expose an audio-input flag, so Voxtral chat models
                    // are detected by id prefix. Voxtral is the only family that accepts `input_audio` chunks
                    // on /v1/chat/completions today.
                    $supportsAudioInput = str_starts_with($modelId, 'voxtral-');

                    if (!$supportsChat) {
                        if (self::supportsEmbeddingGeneration($modelId)) {
                            return self::createEmbeddingModelMetadata($modelId, $modelName);
                        }

                        return new ModelMetadata($modelId, $modelName, [], []);
                    }

                    $capabilities = [
                        CapabilityEnum::textGeneration(),
                        CapabilityEnum::chatHistory(),
                    ];

                    if ($supportsAudioInput) {
                        $options = $audioOptions;
                    } elseif ($supportsVision) {
                        $options = $visionOptions;
                    } else {
                        $options = $textOnlyOptions;
                    }

                    if ($supportsFunctionCalling) {
                        $options = array_merge($options, [
                            new SupportedOption(OptionEnum::functionDeclarations()),
                        ]);
                    }

                    return new ModelMetadata(
                        $modelId,
                        $modelName,
                        $capabilities,
                        $options
                    );
                },
                $modelsData
            )
        );

        $sortCallback = [$this, 'modelSortCallback'];

        if (function_exists('apply_filters')) {
            /**
             * Filters the comparator used to sort Mistral model metadata.
             *
             * Integrators can return any callable with the `usort()` comparator
             * signature `function (ModelMetadata $a, ModelMetadata $b): int`.
             * The default comparator, the directory instance, and the unsorted
             * model list are provided as context so the filter can delegate to
             * the default when only a partial override is desired.
             *
             * @since 1.2.0
             *
             * @param callable                                 $sortCallback Default comparator.
             * @param ProviderForMistralModelMetadataDirectory $directory    Directory instance.
             * @param list<ModelMetadata>                      $models       Unsorted model list.
             */
            $sortCallback = apply_filters(
                'ai_provider_for_mistral_model_sort_callback',
                $sortCallback,
                $this,
                $models
            );
        }

        if (!is_callable($sortCallback)) {
            $sortCallback = [$this, 'modelSortCallback'];
        }

        usort($models, $sortCallback);

        return $models;
    }

    /**
     * Counts how many models in the models API response carry each name.
     *
     * @since n.e.x.t
     *
     * @param list<ModelData> $modelsData The models from the models API response.
     * @return array<string, int> Number of models per name.
     */
    private static function countModelNames(array $modelsData): array
    {
        $nameCounts = [];
        foreach ($modelsData as $modelData) {
            $name = (string) ($modelData['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $nameCounts[$name] = ($nameCounts[$name] ?? 0) + 1;
        }

        return $nameCounts;
    }

    /**
     * Returns the name to show for a model.
     *
     * The models API lists each alias of a model as an entry of its own, and every entry
     * in such a group carries the same name: `mistral-medium-3.5`, `magistral-medium-latest`
     * and `mistral-medium-2604` are all named `mistral-medium-latest`. A name that several
     * entries share cannot tell them apart in a model list, so those entries are named by
     * their ID, which is what a request sends anyway. A name only one entry has is kept.
     *
     * @since n.e.x.t
     *
     * @param ModelData          $modelData  The model from the models API response.
     * @param array<string, int> $nameCounts Number of models per name, from {@see countModelNames()}.
     * @return string The model's display name.
     */
    private static function modelDisplayName(array $modelData, array $nameCounts): string
    {
        $name = (string) ($modelData['name'] ?? '');
        if ($name === '' || ($nameCounts[$name] ?? 0) > 1) {
            return $modelData['id'];
        }

        return $name;
    }

    /**
     * Callback function for sorting models, to be used with `usort()`.
     *
     * The objective is not to be opinionated about which models are better, but to surface commonly used, more recent,
     * and flagship models first. Models without chat support (embeddings, moderation) and legacy open-weights models
     * are pushed to the bottom.
     *
     * @param ModelMetadata $a First model.
     * @param ModelMetadata $b Second model.
     * @return int Comparison result.
     * @since 0.1.0
     * @since n.e.x.t Keeps each variant of a numbered generation, such as Mistral 5 Flash, together.
     *
     */
    protected function modelSortCallback(ModelMetadata $a, ModelMetadata $b): int
    {
        $aId = $a->getId();
        $bId = $b->getId();

        // 1. Generation models before the tail (embeddings, moderation, unusable entries).
        $aInTail = $this->sortsToTail($a);
        $bInTail = $this->sortsToTail($b);
        if ($aInTail && !$bInTail) {
            return 1;
        }
        if ($bInTail && !$aInTail) {
            return -1;
        }

        // 2. Legacy open-weights models sink.
        $aIsLegacy = $this->isLegacyOpenWeight($aId);
        $bIsLegacy = $this->isLegacyOpenWeight($bId);
        if ($aIsLegacy && !$bIsLegacy) {
            return 1;
        }
        if ($bIsLegacy && !$aIsLegacy) {
            return -1;
        }

        // 3. Family rank (lower = surfaced earlier).
        $aRank = $this->modelFamilyRank($aId);
        $bRank = $this->modelFamilyRank($bId);
        if ($aRank !== $bRank) {
            return $aRank <=> $bRank;
        }

        // 4. Within a numbered generation, keep each variant together with its pinned versions,
        //    variants in alphabetical order (`mistral-5-flash` and `mistral-5-0-flash`, then `mistral-5-nano`).
        $aGeneration = $this->generationVariant($aId);
        $bGeneration = $this->generationVariant($bId);
        if ($aGeneration !== null && $bGeneration !== null && $aGeneration['variant'] !== $bGeneration['variant']) {
            return strcmp($aGeneration['variant'], $bGeneration['variant']);
        }

        // 5. Within the same family, prefer the `-latest` alias.
        $aIsLatest = str_contains($aId, '-latest');
        $bIsLatest = str_contains($bId, '-latest');
        if ($aIsLatest && !$bIsLatest) {
            return -1;
        }
        if ($bIsLatest && !$aIsLatest) {
            return 1;
        }

        // 6. Within a generation variant, the unpinned id (`mistral-5-flash`) comes before pinned ones
        //    (`mistral-5-0-flash`), and higher pins first.
        if ($aGeneration !== null && $bGeneration !== null && $aGeneration['minor'] !== $bGeneration['minor']) {
            if ($aGeneration['minor'] === null) {
                return -1;
            }
            if ($bGeneration['minor'] === null) {
                return 1;
            }
            return $bGeneration['minor'] <=> $aGeneration['minor'];
        }

        // 7. Version-numbered ids (`mistral-large-4`) replaced the dated scheme (`mistral-large-2512`), so they
        //    come before dated ids, and higher versions come first.
        $aVersion = $this->modelVersion($aId);
        $bVersion = $this->modelVersion($bId);
        if ($aVersion !== null && $bVersion === null) {
            return -1;
        }
        if ($bVersion !== null && $aVersion === null) {
            return 1;
        }
        if ($aVersion !== null && $bVersion !== null && $aVersion !== $bVersion) {
            return $bVersion <=> $aVersion;
        }

        // 8. Newer dated variants before older ones.
        $aDate = $this->modelDateStamp($aId);
        $bDate = $this->modelDateStamp($bId);
        if ($aDate !== $bDate) {
            return $bDate <=> $aDate;
        }

        // 9. Fallback: deterministic alphabetical.
        return strcmp($aId, $bId);
    }

    /**
     * Determines whether a model sorts into the tail of the list.
     *
     * Models that generate text, images or speech are what integrations reach for most,
     * so models with no capability or only embedding generation sort below them, and the
     * family rank then orders the tail among itself. This used to be a test for any
     * capability at all, which stopped separating anything once embedding models started
     * carrying a capability of their own.
     *
     * @since 1.4.0
     *
     * @param ModelMetadata $model The model to place.
     * @return bool True if the model belongs below the generation models.
     */
    private function sortsToTail(ModelMetadata $model): bool
    {
        foreach ($model->getSupportedCapabilities() as $capability) {
            if (!$capability->isEmbeddingGeneration()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns a family rank for a model id; lower ranks surface earlier.
     *
     * @since 1.2.0
     * @since n.e.x.t Ranks the Mistral 5 family.
     *
     * @param string $id Model id.
     * @return int Rank integer; 200 for unknown families.
     */
    private function modelFamilyRank(string $id): int
    {
        if (str_starts_with($id, 'mistral-large')) {
            return 10;
        }
        if (str_starts_with($id, 'mistral-5-')) {
            // Mistral 5 (Flash, Nano) is newer than Large, but launched in preview, so it
            // ranks just below the stable flagship rather than becoming the default pick.
            return 15;
        }
        if (str_starts_with($id, 'mistral-medium')) {
            return 20;
        }
        if (str_starts_with($id, 'magistral-')) {
            return 30;
        }
        if (str_starts_with($id, 'codestral-') || str_starts_with($id, 'devstral-')) {
            // Code embedding models rank below the general-purpose ones, so model lists
            // offer the general text embedding model first.
            if (str_contains($id, 'embed')) {
                return 115;
            }
            return 40;
        }
        if (str_starts_with($id, 'pixtral-')) {
            return 50;
        }
        if (str_starts_with($id, 'mistral-small')) {
            return 60;
        }
        if (str_starts_with($id, 'ministral-')) {
            return 70;
        }
        if (str_starts_with($id, 'voxtral-')) {
            // Text-to-speech models after the Voxtral chat models.
            if (str_contains($id, '-tts')) {
                return 85;
            }
            return 80;
        }
        if (str_starts_with($id, 'mistral-ocr') || str_starts_with($id, 'mistral-saba')) {
            return 90;
        }
        if (str_starts_with($id, 'mistral-moderation')) {
            return 100;
        }
        if (str_contains($id, 'embed')) {
            return 110;
        }

        return 200;
    }

    /**
     * Extracts a version number from a model id suffix, if present.
     *
     * Matches up to three 1–2 digit segments separated by `-` or `.`, so `mistral-large-4`, `mistral-large-4-0`
     * and `mistral-medium-3.5` are versioned, while 4-digit YYMM stamps such as `mistral-large-2512` are not.
     *
     * @since 1.3.0
     *
     * @param string $id Model id.
     * @return array{int, int, int}|null Major, minor and patch numbers, or null if the id has no version suffix.
     */
    private function modelVersion(string $id): ?array
    {
        if (!preg_match('/-(\d{1,2})(?:[-.](\d{1,2}))?(?:[-.](\d{1,2}))?$/', $id, $matches)) {
            return null;
        }

        return [
            (int) $matches[1],
            (int) ($matches[2] ?? 0),
            (int) ($matches[3] ?? 0),
        ];
    }

    /**
     * Extracts the variant and pinned minor version from a numbered-generation model id.
     *
     * Mistral 5 names its models by generation and then variant, with an optional pinned
     * minor version in between: `mistral-5-flash` and `mistral-5-0-flash` are both Flash.
     * A `-latest` or YYMM suffix is left out of the variant, so those ids join the same group.
     *
     * @since n.e.x.t
     *
     * @param string $id Model id.
     * @return array{variant: string, minor: int|null}|null The variant and pinned minor version,
     *                                                       or null if the id is not of this form.
     */
    private function generationVariant(string $id): ?array
    {
        if (!preg_match('/^mistral-\d{1,2}(?:-(\d{1,2}))?-([a-z][a-z0-9-]*?)(?:-latest|-\d{4})?$/', $id, $matches)) {
            return null;
        }

        return [
            'variant' => $matches[2],
            'minor'   => $matches[1] !== '' ? (int) $matches[1] : null,
        ];
    }

    /**
     * Extracts a YYMM date stamp from a model id suffix, if present.
     *
     * @since 1.2.0
     *
     * @param string $id Model id.
     * @return int YYMM integer, or 0 if no trailing 4-digit stamp is found.
     */
    private function modelDateStamp(string $id): int
    {
        if (preg_match('/-(\d{4})$/', $id, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    /**
     * Returns true for ids that represent legacy open-weights models.
     *
     * @since 1.2.0
     *
     * @param string $id Model id.
     * @return bool Whether the model is a legacy open-weights release.
     */
    private function isLegacyOpenWeight(string $id): bool
    {
        return str_starts_with($id, 'open-') || str_starts_with($id, 'mathstral');
    }
}
