<?php

declare(strict_types=1);

namespace SaarniLauri\AiProviderForMistral\Tests\Unit\Metadata;

use PHPUnit\Framework\TestCase;
use SaarniLauri\AiProviderForMistral\Provider\ProviderForMistral;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Http\Contracts\HttpTransporterInterface;
use WordPress\AiClient\Providers\Http\Contracts\RequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;

/**
 * @covers \SaarniLauri\AiProviderForMistral\Metadata\ProviderForMistralModelMetadataDirectory
 */
class ProviderForMistralModelMetadataDirectoryTest extends TestCase
{
    /**
     * Tests parsing model metadata with capabilities.
     */
    public function testParseResponseToModelMetadataList(): void
    {
        $response = new Response(
            200,
            [],
            json_encode([
                'data' => [
                    [
                        'id' => 'mistral-large-latest',
                        'name' => 'Mistral Large',
                        'capabilities' => [
                            'completion_chat' => true,
                            'function_calling' => true,
                            'vision' => true,
                        ],
                    ],
                    [
                        'id' => 'mistral-embed',
                        'capabilities' => [
                            'completion_chat' => false,
                        ],
                    ],
                    [
                        'id' => 'mistral-moderation-latest',
                        'capabilities' => [
                            'completion_chat' => false,
                        ],
                    ],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $this->assertCount(3, $models);

        $chatModel = $models[0];
        $this->assertInstanceOf(ModelMetadata::class, $chatModel);
        $this->assertSame('mistral-large-latest', $chatModel->getId());
        $this->assertSame('Mistral Large', $chatModel->getName());
        $this->assertContains(CapabilityEnum::textGeneration(), $chatModel->getSupportedCapabilities());
        $this->assertContains(CapabilityEnum::chatHistory(), $chatModel->getSupportedCapabilities());

        $optionNames = array_map(
            static fn (SupportedOption $option): string => $option->getName()->value,
            $chatModel->getSupportedOptions()
        );
        $this->assertContains(OptionEnum::functionDeclarations()->value, $optionNames);
        $this->assertContains(OptionEnum::inputModalities()->value, $optionNames);

        $inputModalitiesOption = $this->findOption($chatModel, OptionEnum::inputModalities());
        $this->assertNotNull($inputModalitiesOption);
        $this->assertTrue(
            $this->supportedModalitiesInclude(
                $inputModalitiesOption->getSupportedValues() ?? [],
                ['text', 'image']
            )
        );

        // A non-chat model this provider has no model class for gets nothing. The tail of
        // the list is ordered by family rank, which puts moderation ahead of embeddings.
        $unusableModel = $models[1];
        $this->assertSame('mistral-moderation-latest', $unusableModel->getId());
        $this->assertSame([], $unusableModel->getSupportedCapabilities());
        $this->assertSame([], $unusableModel->getSupportedOptions());

        $this->assertSame('mistral-embed', $models[2]->getId());
    }

    /**
     * Tests that an embedding model is recognised by ID and given the embedding capability.
     *
     * Mistral reports every capability as false for these models, so there is nothing in
     * the API response to key on.
     */
    public function testEmbeddingModelGetsTheEmbeddingCapability(): void
    {
        $this->requireEmbeddingSupport();

        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'mistral-embed', 'capabilities' => ['completion_chat' => false]],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $embeddingModel = $models[0];
        $this->assertSame('mistral-embed', $embeddingModel->getId());
        $this->assertSame(
            [CapabilityEnum::embeddingGeneration()],
            $embeddingModel->getSupportedCapabilities()
        );

        $embeddingOptionNames = array_map(
            static fn (SupportedOption $option): string => $option->getName()->value,
            $embeddingModel->getSupportedOptions()
        );
        $this->assertContains(OptionEnum::inputModalities()->value, $embeddingOptionNames);
        // mistral-embed returns a fixed vector length and rejects output_dimension.
        $this->assertNotContains(OptionEnum::dimensions()->value, $embeddingOptionNames);
    }

    /**
     * Skips the calling test where the AI client in use has no embedding support.
     */
    private function requireEmbeddingSupport(): void
    {
        if (!ProviderForMistral::supportsEmbeddingGeneration()) {
            $this->markTestSkipped(sprintf(
                'Embedding generation needs AI client %s or newer, and %s is installed.',
                ProviderForMistral::EMBEDDING_GENERATION_MIN_CLIENT_VERSION,
                AiClient::VERSION
            ));
        }
    }

    /**
     * Tests that embedding models sort into the tail, general-purpose ones ahead of code ones.
     *
     * The first embedding model in the list is the one a request that names no model gets,
     * so a code embedding model must not sit ahead of a general-purpose one.
     */
    public function testEmbeddingModelsSortIntoTheTailGeneralPurposeFirst(): void
    {
        $this->requireEmbeddingSupport();

        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'codestral-embed', 'capabilities' => ['completion_chat' => false]],
                    ['id' => 'mistral-embed', 'capabilities' => ['completion_chat' => false]],
                    ['id' => 'mistral-large-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-moderation-latest', 'capabilities' => ['completion_chat' => false]],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $ids = array_map(static fn (ModelMetadata $m): string => $m->getId(), $models);

        $this->assertSame(
            [
                'mistral-large-latest',
                'mistral-moderation-latest',
                'mistral-embed',
                'codestral-embed',
            ],
            $ids
        );
    }

    /**
     * Tests that only the embedding models that accept output_dimension advertise the option.
     */
    public function testDimensionsOptionOnlyOnTruncatableEmbeddingModels(): void
    {
        $this->requireEmbeddingSupport();

        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'mistral-embed', 'capabilities' => ['completion_chat' => false]],
                    ['id' => 'codestral-embed', 'capabilities' => ['completion_chat' => false]],
                    ['id' => 'codestral-embed-2505', 'capabilities' => ['completion_chat' => false]],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $dimensionsById = [];
        foreach ($models as $model) {
            $dimensionsById[$model->getId()] = $this->findOption($model, OptionEnum::dimensions()) !== null;
        }
        ksort($dimensionsById);

        $this->assertSame(
            [
                'codestral-embed' => true,
                'codestral-embed-2505' => true,
                'mistral-embed' => false,
            ],
            $dimensionsById
        );
    }

    /**
     * Tests that the default sort surfaces flagships first and sinks non-chat / legacy models.
     */
    public function testDefaultSortOrdersByFamilyAndRecency(): void
    {
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'codestral-2501', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'codestral-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'magistral-medium-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-embed', 'capabilities' => ['completion_chat' => false]],
                    ['id' => 'mistral-large-2411', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-large-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-medium-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-moderation-latest', 'capabilities' => ['completion_chat' => false]],
                    ['id' => 'mistral-small-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'open-mistral-nemo', 'capabilities' => ['completion_chat' => true]],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $ids = array_map(static fn (ModelMetadata $m): string => $m->getId(), $models);

        $this->assertSame(
            [
                'mistral-large-latest',
                'mistral-large-2411',
                'mistral-medium-latest',
                'magistral-medium-latest',
                'codestral-latest',
                'codestral-2501',
                'mistral-small-latest',
                'open-mistral-nemo',
                'mistral-moderation-latest',
                'mistral-embed',
            ],
            $ids
        );
    }

    /**
     * Tests that legacy open-weights chat models sink below other chat models but stay above the tail.
     *
     * The chat model has an unknown family, so it shares the legacy models' family rank and
     * sorts after them by ID. Only the legacy rule can place it first. Mistral's live model
     * list no longer returns legacy models, so this is the only place the rule is checked.
     */
    public function testLegacyOpenWeightsModelsSinkBelowOtherChatModels(): void
    {
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'mathstral-7b', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-embed', 'capabilities' => ['completion_chat' => false]],
                    ['id' => 'open-mistral-nemo', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'some-new-chat-model', 'capabilities' => ['completion_chat' => true]],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $ids = array_map(static fn (ModelMetadata $m): string => $m->getId(), $models);

        $this->assertSame('some-new-chat-model', $ids[0]);
        $this->assertSame(['mathstral-7b', 'open-mistral-nemo'], array_slice($ids, 1, 2));
        $this->assertSame('mistral-embed', $ids[3]);
    }

    /**
     * Tests that version-numbered ids sort above dated ids in the same family, highest version first.
     */
    public function testDefaultSortOrdersVersionNumberedIdsBeforeDatedIds(): void
    {
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'mistral-large-2512', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-large-4', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-large-4-0', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-large-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-medium', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-medium-2604', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-medium-3', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-medium-3-5', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-medium-3.5', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-medium-latest', 'capabilities' => ['completion_chat' => true]],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $ids = array_map(static fn (ModelMetadata $m): string => $m->getId(), $models);

        $this->assertSame(
            [
                'mistral-large-latest',
                'mistral-large-4',
                'mistral-large-4-0',
                'mistral-large-2512',
                'mistral-medium-latest',
                'mistral-medium-3-5',
                'mistral-medium-3.5',
                'mistral-medium-3',
                'mistral-medium-2604',
                'mistral-medium',
            ],
            $ids
        );
    }

    /**
     * Tests that the Mistral 5 family sorts between Mistral Large and Mistral Medium, each variant together.
     *
     * Without its own rank the family falls to the unknown-family rank and sorts below
     * every other chat model. Without the variant grouping the pinned `-0-` ids sort
     * alphabetically ahead of both variants and split Flash from its pinned id.
     */
    public function testMistral5ModelsSortBetweenLargeAndMedium(): void
    {
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'ministral-8b-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-5-0-nano', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-5-nano', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-5-0-flash', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-5-flash', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-large-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-medium-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'voxtral-small-latest', 'capabilities' => ['completion_chat' => true]],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $ids = array_map(static fn (ModelMetadata $m): string => $m->getId(), $models);

        $this->assertSame(
            [
                'mistral-large-latest',
                'mistral-5-flash',
                'mistral-5-0-flash',
                'mistral-5-nano',
                'mistral-5-0-nano',
                'mistral-medium-latest',
                'ministral-8b-latest',
                'voxtral-small-latest',
            ],
            $ids
        );
    }

    /**
     * Tests that models sharing a name are named by their ID, and that a unique name is kept.
     *
     * The models API gives every alias of a model an entry of its own, all with the name of
     * the group, so the name alone listed `mistral-medium-latest` once per alias.
     */
    public function testModelsSharingANameAreNamedByTheirId(): void
    {
        $chat = ['completion_chat' => true];
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'mistral-medium-latest', 'name' => 'mistral-medium-latest', 'capabilities' => $chat],
                    ['id' => 'mistral-medium-3.5', 'name' => 'mistral-medium-latest', 'capabilities' => $chat],
                    ['id' => 'magistral-medium-latest', 'name' => 'mistral-medium-latest', 'capabilities' => $chat],
                    ['id' => 'voxtral-small-2507', 'name' => 'Voxtral Small Transcribe', 'capabilities' => $chat],
                    ['id' => 'voxtral-small-latest', 'name' => 'Voxtral Small Transcribe', 'capabilities' => $chat],
                    ['id' => 'mistral-large-latest', 'name' => 'Mistral Large', 'capabilities' => $chat],
                    ['id' => 'mistral-small-latest', 'name' => '', 'capabilities' => $chat],
                    ['id' => 'ministral-8b-latest', 'capabilities' => $chat],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $names = [];
        foreach ($models as $model) {
            $names[$model->getId()] = $model->getName();
        }
        ksort($names);

        $expected = [
            'magistral-medium-latest' => 'magistral-medium-latest',
            'ministral-8b-latest' => 'ministral-8b-latest',
            'mistral-large-latest' => 'Mistral Large',
            'mistral-medium-3.5' => 'mistral-medium-3.5',
            'mistral-medium-latest' => 'mistral-medium-latest',
            'mistral-small-latest' => 'mistral-small-latest',
            'voxtral-small-2507' => 'voxtral-small-2507',
            'voxtral-small-latest' => 'voxtral-small-latest',
        ];
        $this->assertSame($expected, $names);
    }

    /**
     * Tests that every chat model advertises a text+document input modality.
     */
    public function testDocumentInputModalityOnChatModels(): void
    {
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    [
                        'id' => 'mistral-small-latest',
                        'capabilities' => ['completion_chat' => true],
                    ],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $inputModalities = $this->findOption($models[0], OptionEnum::inputModalities());
        $this->assertNotNull($inputModalities);
        $this->assertTrue(
            $this->supportedModalitiesInclude(
                $inputModalities->getSupportedValues() ?? [],
                ['text', 'document']
            ),
            'Expected chat model to advertise a [text, document] input modality combination.'
        );
    }

    /**
     * Tests that vision-capable models advertise text+image+document in their input modalities.
     */
    public function testVisionPlusDocumentModalityOnVisionModels(): void
    {
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    [
                        'id' => 'pixtral-large-latest',
                        'capabilities' => ['completion_chat' => true, 'vision' => true],
                    ],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $inputModalities = $this->findOption($models[0], OptionEnum::inputModalities());
        $this->assertNotNull($inputModalities);
        $this->assertTrue(
            $this->supportedModalitiesInclude(
                $inputModalities->getSupportedValues() ?? [],
                ['text', 'image', 'document']
            ),
            'Expected vision model to advertise a [text, image, document] input modality combination.'
        );
    }

    /**
     * Tests that the audio input modality is only attached to voxtral-* models.
     */
    public function testAudioInputModalityOnVoxtralOnly(): void
    {
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    [
                        'id' => 'voxtral-small-latest',
                        'capabilities' => ['completion_chat' => true],
                    ],
                    [
                        'id' => 'mistral-large-latest',
                        'capabilities' => ['completion_chat' => true, 'vision' => true],
                    ],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $byId = [];
        foreach ($models as $model) {
            $byId[$model->getId()] = $model;
        }

        $voxtralInputs = $this->findOption($byId['voxtral-small-latest'], OptionEnum::inputModalities());
        $this->assertNotNull($voxtralInputs);
        $this->assertTrue(
            $this->supportedModalitiesInclude(
                $voxtralInputs->getSupportedValues() ?? [],
                ['text', 'audio']
            ),
            'Expected Voxtral model to advertise a [text, audio] input modality combination.'
        );

        $mistralInputs = $this->findOption($byId['mistral-large-latest'], OptionEnum::inputModalities());
        $this->assertNotNull($mistralInputs);
        $this->assertFalse(
            $this->supportedModalitiesInclude(
                $mistralInputs->getSupportedValues() ?? [],
                ['text', 'audio']
            ),
            'Non-Voxtral chat models should not advertise an audio input modality combination.'
        );
    }

    /**
     * Tests that models flagged with `audio_speech` are registered as text-to-speech models.
     */
    public function testTextToSpeechModelsAreDetectedFromAudioSpeechFlag(): void
    {
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    [
                        'id' => 'voxtral-mini-tts-3-0',
                        'capabilities' => ['completion_chat' => false, 'audio_speech' => true],
                    ],
                    [
                        'id' => 'voxtral-mini-transcribe-3-0',
                        'capabilities' => ['completion_chat' => false, 'audio_speech' => false],
                    ],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $this->assertSame('voxtral-mini-tts-3-0', $models[0]->getId());
        $this->assertEquals(
            [CapabilityEnum::textToSpeechConversion(), CapabilityEnum::speechGeneration()],
            $models[0]->getSupportedCapabilities()
        );

        $inputModalitiesOption = $this->findOption($models[0], OptionEnum::inputModalities());
        $this->assertNotNull($inputModalitiesOption);
        $this->assertTrue(
            $this->supportedModalitiesInclude($inputModalitiesOption->getSupportedValues() ?? [], ['text', 'audio'])
        );

        $outputModalitiesOption = $this->findOption($models[0], OptionEnum::outputModalities());
        $this->assertNotNull($outputModalitiesOption);
        $this->assertSame([[ModalityEnum::audio()]], $outputModalitiesOption->getSupportedValues());

        $voiceOption = $this->findOption($models[0], OptionEnum::outputSpeechVoice());
        $this->assertNotNull($voiceOption);
        $this->assertTrue($voiceOption->isSupportedValue('any-saved-voice-id'));

        $this->assertNotNull($this->findOption($models[0], OptionEnum::outputMimeType()));
        $this->assertNull($this->findOption($models[0], OptionEnum::functionDeclarations()));

        $this->assertSame('voxtral-mini-transcribe-3-0', $models[1]->getId());
        $this->assertSame([], $models[1]->getSupportedCapabilities());
    }

    /**
     * Tests that text-to-speech models sort after the Voxtral chat models, with the `-latest` alias first.
     */
    public function testTextToSpeechModelsSortAfterVoxtralChatModels(): void
    {
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'voxtral-mini-tts-latest', 'capabilities' => ['audio_speech' => true]],
                    ['id' => 'voxtral-mini-tts-3-0', 'capabilities' => ['audio_speech' => true]],
                    ['id' => 'voxtral-small-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'voxtral-mini-tts-2603', 'capabilities' => ['audio_speech' => true]],
                    ['id' => 'voxtral-mini-tts-3', 'capabilities' => ['audio_speech' => true]],
                    ['id' => 'mistral-embed', 'capabilities' => ['completion_chat' => false]],
                    ['id' => 'mistral-ocr-latest', 'capabilities' => ['completion_chat' => true]],
                ],
            ])
        );

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $models = $directory->exposeParseResponseToModelMetadataList($response);

        $this->assertSame(
            [
                'voxtral-small-latest',
                'voxtral-mini-tts-latest',
                'voxtral-mini-tts-3',
                'voxtral-mini-tts-3-0',
                'voxtral-mini-tts-2603',
                'mistral-ocr-latest',
                'mistral-embed',
            ],
            array_map(static fn (ModelMetadata $m): string => $m->getId(), $models)
        );
    }

    /**
     * Tests that subclasses can override the sort callback, proving the comparator is dispatched rather than inlined.
     *
     * The public WordPress filter `ai_provider_for_mistral_model_sort_callback` is only available when WordPress is
     * loaded, but the dispatch path is the same — so exercising it via subclass override gives equivalent coverage in
     * the unit test harness.
     */
    public function testSortCallbackIsDispatchedSoItCanBeOverridden(): void
    {
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'aaa', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'zzz', 'capabilities' => ['completion_chat' => true]],
                ],
            ])
        );

        $directory = new class extends MockProviderForMistralModelMetadataDirectory {
            protected function modelSortCallback(ModelMetadata $a, ModelMetadata $b): int
            {
                return strcmp($b->getId(), $a->getId());
            }
        };

        $models = $directory->exposeParseResponseToModelMetadataList($response);
        $ids = array_map(static fn (ModelMetadata $m): string => $m->getId(), $models);

        $this->assertSame(['zzz', 'aaa'], $ids);
    }

    /**
     * Tests that the image generation model is added next to the API models without replacing
     * the chat entry of the model its agent runs on.
     */
    public function testListModelsAddsImageGenerationModel(): void
    {
        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'mistral-large-latest', 'capabilities' => ['completion_chat' => true]],
                    ['id' => 'mistral-medium-latest', 'capabilities' => ['completion_chat' => true]],
                ],
            ])
        );

        $requestAuthentication = $this->createStub(RequestAuthenticationInterface::class);
        $requestAuthentication->method('authenticateRequest')->willReturnArgument(0);
        $httpTransporter = $this->createStub(HttpTransporterInterface::class);
        $httpTransporter->method('send')->willReturn($response);

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $directory->setRequestAuthentication($requestAuthentication);
        $directory->setHttpTransporter($httpTransporter);
        $models = $directory->exposeSendListModelsRequest();

        $this->assertSame(
            ['mistral-large-latest', 'mistral-medium-latest', 'mistral-medium-image-generation'],
            array_keys($models)
        );

        $imageModel = $models['mistral-medium-image-generation'];
        $this->assertSame('Mistral Medium (Image Generation)', $imageModel->getName());
        $this->assertEquals([CapabilityEnum::imageGeneration()], $imageModel->getSupportedCapabilities());

        $this->assertContains(
            CapabilityEnum::textGeneration(),
            $models['mistral-medium-latest']->getSupportedCapabilities()
        );
    }

    /**
     * Tests that a regional endpoint lists no image generation model and caches its list apart.
     *
     * The regional endpoints do not serve the Conversations API that image generation uses.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRegionalEndpointListsNoImageGenerationModel(): void
    {
        define('AI_PROVIDER_FOR_MISTRAL_REGION', 'eu');

        $response = new Response(
            200,
            [],
            (string) json_encode([
                'data' => [
                    ['id' => 'mistral-medium-latest', 'capabilities' => ['completion_chat' => true]],
                ],
            ])
        );

        $requestAuthentication = $this->createStub(RequestAuthenticationInterface::class);
        $requestAuthentication->method('authenticateRequest')->willReturnArgument(0);
        $httpTransporter = $this->createMock(HttpTransporterInterface::class);
        $httpTransporter->expects($this->once())
            ->method('send')
            ->with($this->callback(
                static fn ($request): bool => $request->getUri() === 'https://api.eu.mistral.ai/v1/models'
            ))
            ->willReturn($response);

        $directory = new MockProviderForMistralModelMetadataDirectory();
        $directory->setRequestAuthentication($requestAuthentication);
        $directory->setHttpTransporter($httpTransporter);

        $this->assertSame(['mistral-medium-latest'], array_keys($directory->exposeSendListModelsRequest()));
        $this->assertStringEndsWith('_' . ProviderForMistral::VERSION . '_eu', $directory->exposeGetBaseCacheKey());
    }

    /**
     * Tests that the model list cache key includes the plugin version, so a plugin update
     * does not keep serving a model list cached by the previous version.
     */
    public function testCacheKeyIncludesPluginVersion(): void
    {
        $directory = new MockProviderForMistralModelMetadataDirectory();

        $this->assertSame(
            'ai_client_' . AiClient::VERSION . '_' . md5(MockProviderForMistralModelMetadataDirectory::class)
                . '_' . ProviderForMistral::VERSION,
            $directory->exposeGetBaseCacheKey()
        );
    }

    /**
     * Tests that the version constant matches the version in the plugin header.
     */
    public function testVersionConstantMatchesPluginHeader(): void
    {
        $pluginFile = (string) file_get_contents(dirname(__DIR__, 3) . '/ai-provider-for-mistral.php');
        $this->assertSame(1, preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $pluginFile, $matches));
        $this->assertSame($matches[1], ProviderForMistral::VERSION);
    }

    /**
     * Finds a supported option by name.
     *
     * @param ModelMetadata $model
     * @param OptionEnum $option
     * @return SupportedOption|null
     */
    private function findOption(ModelMetadata $model, OptionEnum $option): ?SupportedOption
    {
        foreach ($model->getSupportedOptions() as $supportedOption) {
            if ($supportedOption->getName()->is($option)) {
                return $supportedOption;
            }
        }

        return null;
    }

    /**
     * Checks if the supported modality values include the expected set.
     *
     * @param list<mixed> $supportedValues
     * @param list<string> $expected
     * @return bool
     */
    private function supportedModalitiesInclude(array $supportedValues, array $expected): bool
    {
        foreach ($supportedValues as $value) {
            if (!is_array($value)) {
                continue;
            }

            $modalities = array_map(
                static function ($modality): ?string {
                    return $modality instanceof ModalityEnum ? $modality->value : null;
                },
                $value
            );

            $modalities = array_values(array_filter($modalities));
            sort($modalities);

            $expectedSorted = $expected;
            sort($expectedSorted);

            if ($modalities === $expectedSorted) {
                return true;
            }
        }

        return false;
    }
}
