<?php

declare(strict_types=1);

namespace SaarniLauri\AiProviderForMistral\Provider;

use SaarniLauri\AiProviderForMistral\Metadata\ProviderForMistralModelMetadataDirectory;
use SaarniLauri\AiProviderForMistral\Models\ProviderForMistralEmbeddingGenerationModel;
use SaarniLauri\AiProviderForMistral\Models\ProviderForMistralImageGenerationModel;
use SaarniLauri\AiProviderForMistral\Models\ProviderForMistralTextGenerationModel;
use SaarniLauri\AiProviderForMistral\Models\ProviderForMistralTextToSpeechConversionModel;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiProvider;
use WordPress\AiClient\Providers\ApiBasedImplementation\ListModelsApiBasedProviderAvailability;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\Enums\RequestAuthenticationMethod;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;

/**
 * Class for the WordPress AI Client provider for Mistral.
 *
 * @since 0.1.0
 */
class ProviderForMistral extends AbstractApiProvider
{
    /**
     * The plugin version.
     *
     * Kept here rather than in the plugin file, which is not part of the Composer package.
     *
     * @since 1.3.2
     *
     * @var string
     */
    public const VERSION = '1.4.0';

    /**
     * The AI client version that introduced embedding generation.
     *
     * @since 1.4.0
     *
     * @var string
     */
    public const EMBEDDING_GENERATION_MIN_CLIENT_VERSION = '1.4.0';

    /**
     * Determines whether the AI client in use can generate embeddings.
     *
     * Below the required version the embedding interface, the builder, the result DTOs
     * and the dimensions option are all absent, which makes the provider's embedding
     * model class impossible to load. Nothing may advertise the capability or construct
     * that class unless this returns true.
     *
     * @since 1.4.0
     *
     * @return bool True if embedding generation is available.
     */
    public static function supportsEmbeddingGeneration(): bool
    {
        return version_compare(AiClient::VERSION, self::EMBEDDING_GENERATION_MIN_CLIENT_VERSION, '>=');
    }

    /**
     * The regions with an inference endpoint of their own, as `AI_PROVIDER_FOR_MISTRAL_REGION` names them.
     *
     * @since n.e.x.t
     *
     * @var list<string>
     */
    public const REGIONS = ['eu', 'us'];

    /**
     * Returns the region requests are sent to, from the `AI_PROVIDER_FOR_MISTRAL_REGION` constant.
     *
     * @since n.e.x.t
     *
     * @return string|null The region, or null for the global endpoint.
     * @throws RuntimeException If the constant names a region Mistral has no endpoint for.
     */
    public static function region(): ?string
    {
        if (!defined('AI_PROVIDER_FOR_MISTRAL_REGION')) {
            return null;
        }

        return self::parseRegion(constant('AI_PROVIDER_FOR_MISTRAL_REGION'));
    }

    /**
     * Reads a region setting.
     *
     * An empty value and `global` mean the global endpoint. Anything else that is not a
     * region in {@see REGIONS} is an error rather than a fall back to the global endpoint,
     * which makes no promise of where inference runs: a site that asks for EU inference
     * must not end up sending its requests elsewhere because of a typo.
     *
     * @since n.e.x.t
     *
     * @param mixed $value The setting.
     * @return string|null The region, or null for the global endpoint.
     * @throws RuntimeException If the value names a region Mistral has no endpoint for.
     */
    public static function parseRegion($value): ?string
    {
        if ($value === null || $value === false) {
            return null;
        }

        $region = is_string($value) ? strtolower(trim($value)) : null;
        if ($region === '' || $region === 'global') {
            return null;
        }

        if ($region === null || !in_array($region, self::REGIONS, true)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new RuntimeException(sprintf(
                'AI_PROVIDER_FOR_MISTRAL_REGION must be one of "%s", or empty for the global endpoint. Got: %s',
                implode('", "', self::REGIONS),
                var_export($value, true) // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
            ));
        }

        return $region;
    }

    /**
     * Determines whether images can be generated through the endpoint in use.
     *
     * Image generation runs the `image_generation` tool through the Conversations API,
     * which the regional endpoints do not serve.
     *
     * @since n.e.x.t
     *
     * @return bool True if image generation is available.
     */
    public static function supportsImageGeneration(): bool
    {
        return self::region() === null;
    }

    /**
     * {@inheritDoc}
     *
     * The global endpoint unless `AI_PROVIDER_FOR_MISTRAL_REGION` names a region, in
     * which case requests go to that region's endpoint and inference runs there.
     *
     * @since 0.1.0
     * @since n.e.x.t Sends requests to the regional endpoint `AI_PROVIDER_FOR_MISTRAL_REGION` names.
     */
    protected static function baseUrl(): string
    {
        $region = self::region();
        if ($region === null) {
            return 'https://api.mistral.ai/v1';
        }

        return "https://api.{$region}.mistral.ai/v1";
    }

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected static function createModel(
        ModelMetadata $modelMetadata,
        ProviderMetadata $providerMetadata
    ): ModelInterface {
        $capabilities = $modelMetadata->getSupportedCapabilities();
        foreach ($capabilities as $capability) {
            if ($capability->isImageGeneration()) {
                return new ProviderForMistralImageGenerationModel($modelMetadata, $providerMetadata);
            }
        }
        foreach ($capabilities as $capability) {
            if ($capability->isTextToSpeechConversion()) {
                return new ProviderForMistralTextToSpeechConversionModel($modelMetadata, $providerMetadata);
            }
        }
        foreach ($capabilities as $capability) {
            if ($capability->isTextGeneration()) {
                return new ProviderForMistralTextGenerationModel($modelMetadata, $providerMetadata);
            }
        }
        /*
         * The version is checked again here, and not only where the capability is
         * advertised, so that metadata built by hand falls through to the exception
         * below instead of failing to load the model class.
         */
        if (self::supportsEmbeddingGeneration()) {
            foreach ($capabilities as $capability) {
                if ($capability->isEmbeddingGeneration()) {
                    return new ProviderForMistralEmbeddingGenerationModel($modelMetadata, $providerMetadata);
                }
            }
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        throw new RuntimeException(
            'Unsupported model capabilities: ' . implode(', ', $capabilities)
        );
    }

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected static function createProviderMetadata(): ProviderMetadata
    {
        $providerMetadataArgs = [
            'mistral',
            'Mistral',
            ProviderTypeEnum::cloud(),
            'https://console.mistral.ai/api-keys',
            RequestAuthenticationMethod::apiKey()
        ];
        // Provider description support was added in 1.2.0.
        if (version_compare(AiClient::VERSION, '1.2.0', '>=')) {
            /*
             * Embeddings are only mentioned where the client can generate them. Each
             * variant stays a literal string so that translation tooling can extract it.
             */
            $supportsEmbeddings = self::supportsEmbeddingGeneration();
            // For WordPress, we should translate the description.
            if (function_exists('__')) {
                $providerMetadataArgs[] = $supportsEmbeddings
                    // phpcs:ignore Generic.Files.LineLength.TooLong
                    ? __('Text, image, speech, and embedding generation with Mistral AI models.', 'ai-provider-for-mistral')
                    // phpcs:ignore Generic.Files.LineLength.TooLong
                    : __('Text, image, and speech generation with Mistral AI models.', 'ai-provider-for-mistral');
            } else {
                $providerMetadataArgs[] = $supportsEmbeddings
                    ? 'Text, image, speech, and embedding generation with Mistral AI models.'
                    : 'Text, image, and speech generation with Mistral AI models.';
            }
        }
        // Provider logoPath support was added in 1.3.0.
        if (version_compare(AiClient::VERSION, '1.3.0', '>=')) {
            $providerMetadataArgs[] = dirname(__DIR__, 2) . '/assets/images/mistral.svg';
        }
        return new ProviderMetadata(...$providerMetadataArgs);
    }

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected static function createProviderAvailability(): ProviderAvailabilityInterface
    {
        // Check valid API access by attempting to list models.
        return new ListModelsApiBasedProviderAvailability(
            static::modelMetadataDirectory()
        );
    }

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface
    {
        return new ProviderForMistralModelMetadataDirectory();
    }
}
