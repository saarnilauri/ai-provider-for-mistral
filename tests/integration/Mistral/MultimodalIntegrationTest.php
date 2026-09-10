<?php

declare(strict_types=1);

namespace SaarniLauri\AiProviderForMistral\Tests\Integration\Mistral;

use SaarniLauri\AiProviderForMistral\Provider\ProviderForMistral;
use SaarniLauri\AiProviderForMistral\Tests\Integration\Traits\IntegrationTestTrait;
use PHPUnit\Framework\TestCase;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\ProviderRegistry;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;

/**
 * Integration tests for the 1.2.0 multimodal and model-sorting changes.
 *
 * Covers, against the real Mistral API:
 *  - Default sort order surfaces flagship chat models first.
 *  - Legacy open-weights and non-chat models sink to the bottom.
 *  - Document input modality is declared on chat models.
 *  - Audio input modality is declared only on voxtral-* models.
 *  - Chat completions accept a `document_url` content chunk end-to-end.
 *
 * Requires the MISTRAL_API_KEY environment variable.
 *
 * @group integration
 * @group mistral
 *
 * @coversNothing
 */
class MultimodalIntegrationTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * Publicly accessible PDF used in Mistral's own document QnA examples.
     */
    private const DOCUMENT_URL = 'https://arxiv.org/pdf/1805.04770';

    private ProviderRegistry $registry;

    /**
     * @var list<ModelMetadata>
     */
    private array $models;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requireApiKey('MISTRAL_API_KEY');

        $this->registry = new ProviderRegistry();
        $this->registry->registerProvider(ProviderForMistral::class);

        $this->models = ProviderForMistral::modelMetadataDirectory()->listModelMetadata();
    }

    public function testFirstSortedChatModelIsMistralLargeFlagship(): void
    {
        $this->assertNotEmpty($this->models, 'Expected /v1/models to return at least one entry.');

        $firstChatModelId = null;
        foreach ($this->models as $model) {
            if ($this->generatesText($model)) {
                $firstChatModelId = $model->getId();
                break;
            }
        }

        $this->assertNotNull($firstChatModelId, 'Expected at least one chat-capable model.');
        $this->assertStringStartsWith(
            'mistral-large',
            $firstChatModelId,
            sprintf('Expected first chat model to be a Mistral Large flagship, got "%s".', $firstChatModelId)
        );
    }

    /**
     * Tests that models which generate nothing from a prompt sort below those that do.
     *
     * Embeddings, moderation and anything this provider has no model class for all belong
     * below the text, image and speech models. Classifying them by whether they carry any
     * capability at all stopped working once embedding models gained one of their own.
     */
    public function testModelsThatGenerateNothingSinkBelowTheOnesThatDo(): void
    {
        $lastGeneratingIndex = null;
        $firstTailIndex = null;

        foreach ($this->models as $index => $model) {
            if ($this->generatesFromPrompt($model)) {
                $lastGeneratingIndex = $index;
            } elseif ($firstTailIndex === null) {
                $firstTailIndex = $index;
            }
        }

        if ($firstTailIndex === null) {
            $this->markTestSkipped('Every model returned by the API generates from a prompt.');
        }

        $this->assertNotNull($lastGeneratingIndex);
        $this->assertGreaterThan(
            $lastGeneratingIndex,
            $firstTailIndex,
            'Embeddings, moderation and unusable entries should sort after every generation model.'
        );
    }

    /**
     * Tests that the embedding models sort into the tail rather than among the chat models.
     */
    public function testEmbeddingModelsSortIntoTheTail(): void
    {
        $lastTextIndex = null;
        $firstEmbeddingIndex = null;

        foreach ($this->models as $index => $model) {
            if ($this->generatesText($model)) {
                $lastTextIndex = $index;
                continue;
            }

            foreach ($model->getSupportedCapabilities() as $capability) {
                if ($capability->isEmbeddingGeneration() && $firstEmbeddingIndex === null) {
                    $firstEmbeddingIndex = $index;
                }
            }
        }

        if ($firstEmbeddingIndex === null) {
            $this->markTestSkipped(
                'No embedding models carry the capability; the AI client in use may predate it.'
            );
        }

        $this->assertNotNull($lastTextIndex);
        $this->assertGreaterThan(
            $lastTextIndex,
            $firstEmbeddingIndex,
            'Embedding models should sort after every text generation model.'
        );
    }

    public function testOpenWeightsModelsSinkBelowPrimaryChatModels(): void
    {
        $firstOpenWeightIndex = null;
        $primaryChatModelSeen = false;

        foreach ($this->models as $index => $model) {
            $id = $model->getId();
            $isLegacy = str_starts_with($id, 'open-') || str_starts_with($id, 'mathstral');
            $isChat = $this->generatesText($model);

            if ($isLegacy) {
                if ($firstOpenWeightIndex === null) {
                    $firstOpenWeightIndex = $index;
                }
                continue;
            }

            if ($isChat) {
                $primaryChatModelSeen = true;
                if ($firstOpenWeightIndex !== null) {
                    $this->fail(sprintf(
                        'Non-legacy chat model "%s" (index %d) appeared after legacy open-weights '
                        . 'model at index %d — primary models should sort above legacy ones.',
                        $id,
                        $index,
                        $firstOpenWeightIndex
                    ));
                }
            }
        }

        if ($firstOpenWeightIndex === null) {
            $this->markTestSkipped('No legacy open-weights models returned; nothing to verify.');
        }

        $this->assertTrue(
            $primaryChatModelSeen,
            'Expected at least one non-legacy chat model before the first legacy open-weights entry.'
        );
    }

    /**
     * Determines whether a model generates content from a prompt.
     *
     * The default sort places models that generate text, images or speech above those
     * with no capability or only embedding generation, so this is what separates the
     * two groups.
     *
     * @param ModelMetadata $model The model to classify.
     * @return bool True if the model has a capability other than embedding generation.
     */
    private function generatesFromPrompt(ModelMetadata $model): bool
    {
        foreach ($model->getSupportedCapabilities() as $capability) {
            if (!$capability->isEmbeddingGeneration()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determines whether a model generates text.
     *
     * @param ModelMetadata $model The model to classify.
     * @return bool True if the model generates text.
     */
    private function generatesText(ModelMetadata $model): bool
    {
        foreach ($model->getSupportedCapabilities() as $capability) {
            if ($capability->isTextGeneration()) {
                return true;
            }
        }

        return false;
    }

    public function testDocumentInputModalityDeclaredOnChatModels(): void
    {
        $target = $this->findModelById('mistral-small-latest')
            ?? $this->findModelById('mistral-large-latest');

        if ($target === null) {
            $this->markTestSkipped('Neither mistral-small-latest nor mistral-large-latest was returned.');
        }

        $this->assertTrue(
            $this->supportsInputModalityCombination(
                $target,
                [ModalityEnum::text(), ModalityEnum::document()]
            ),
            sprintf(
                'Expected %s to advertise a [text, document] input modality combination.',
                $target->getId()
            )
        );
    }

    public function testAudioInputModalityOnVoxtralOnly(): void
    {
        $voxtralChatModel = null;
        $nonVoxtralChatModel = null;

        foreach ($this->models as $model) {
            if ($model->getSupportedCapabilities() === []) {
                continue;
            }
            if (str_starts_with($model->getId(), 'voxtral-')) {
                $voxtralChatModel = $voxtralChatModel ?? $model;
            } elseif (str_starts_with($model->getId(), 'mistral-')) {
                $nonVoxtralChatModel = $nonVoxtralChatModel ?? $model;
            }
        }

        if ($voxtralChatModel === null) {
            $this->markTestSkipped('No voxtral-* chat model returned by the API.');
        }

        $this->assertTrue(
            $this->supportsInputModalityCombination(
                $voxtralChatModel,
                [ModalityEnum::text(), ModalityEnum::audio()]
            ),
            sprintf(
                'Expected %s to advertise a [text, audio] input modality combination.',
                $voxtralChatModel->getId()
            )
        );

        $this->assertNotNull(
            $nonVoxtralChatModel,
            'Expected at least one non-Voxtral Mistral chat model for the comparison.'
        );
        $this->assertFalse(
            $this->supportsInputModalityCombination(
                $nonVoxtralChatModel,
                [ModalityEnum::text(), ModalityEnum::audio()]
            ),
            sprintf(
                'Expected %s NOT to advertise an [text, audio] input modality combination.',
                $nonVoxtralChatModel->getId()
            )
        );
    }

    public function testChatCompletionAcceptsDocumentUrlPart(): void
    {
        $document = new File(self::DOCUMENT_URL, 'application/pdf');

        $prompt = [
            new Message(MessageRoleEnum::user(), [
                new MessagePart('Summarize this document in a single short sentence.'),
                new MessagePart($document),
            ]),
        ];

        $result = AiClient::prompt($prompt, $this->registry)
            ->usingProvider('mistral')
            ->usingModelPreference('mistral-small-latest')
            ->generateTextResult();

        $this->assertInstanceOf(GenerativeAiResult::class, $result);

        $text = trim($result->toText());
        $this->assertNotSame('', $text, 'Expected a non-empty response for document summarization.');
        $this->assertGreaterThan(
            20,
            strlen($text),
            sprintf('Expected a substantive summary, got "%s".', $text)
        );
    }

    private function findModelById(string $id): ?ModelMetadata
    {
        foreach ($this->models as $model) {
            if ($model->getId() === $id) {
                return $model;
            }
        }
        return null;
    }

    /**
     * @param list<ModalityEnum> $expected
     */
    private function supportsInputModalityCombination(ModelMetadata $model, array $expected): bool
    {
        $expectedValues = array_map(static fn (ModalityEnum $m): string => $m->value, $expected);
        sort($expectedValues);

        foreach ($model->getSupportedOptions() as $option) {
            if (!$option->getName()->is(OptionEnum::inputModalities())) {
                continue;
            }

            foreach ($option->getSupportedValues() ?? [] as $combination) {
                if (!is_array($combination)) {
                    continue;
                }
                $values = array_values(array_filter(array_map(
                    static fn ($m): ?string => $m instanceof ModalityEnum ? $m->value : null,
                    $combination
                )));
                sort($values);

                if ($values === $expectedValues) {
                    return true;
                }
            }
        }

        return false;
    }
}
