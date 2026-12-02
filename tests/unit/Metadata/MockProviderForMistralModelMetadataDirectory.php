<?php

declare(strict_types=1);

namespace SaarniLauri\AiProviderForMistral\Tests\Unit\Metadata;

use SaarniLauri\AiProviderForMistral\Metadata\ProviderForMistralModelMetadataDirectory;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;

/**
 * Mock class for testing ProviderForMistralModelMetadataDirectory.
 */
class MockProviderForMistralModelMetadataDirectory extends ProviderForMistralModelMetadataDirectory
{
    /**
     * Exposes parseResponseToModelMetadataList for testing.
     *
     * @param Response $response
     * @return list<ModelMetadata>
     */
    public function exposeParseResponseToModelMetadataList(Response $response): array
    {
        return $this->parseResponseToModelMetadataList($response);
    }

    /**
     * Exposes getBaseCacheKey for testing.
     *
     * @return string
     */
    public function exposeGetBaseCacheKey(): string
    {
        return $this->getBaseCacheKey();
    }

    /**
     * Exposes sendListModelsRequest for testing.
     *
     * @return array<string, ModelMetadata>
     */
    public function exposeSendListModelsRequest(): array
    {
        return $this->sendListModelsRequest();
    }
}
