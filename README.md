# AI Provider for Mistral

A third-party provider for [Mistral](https://mistral.ai/) in the [PHP AI Client](https://github.com/WordPress/php-ai-client) SDK. Works as both a Composer package and a WordPress plugin.

This project is independent and is not affiliated with, endorsed by, or sponsored by Mistral AI.

## Requirements

- PHP 7.4 or higher
- [wordpress/php-ai-client](https://github.com/WordPress/php-ai-client) must be installed

## Installation

### As a Composer Package

```bash
composer require saarnilauri/ai-provider-for-mistral
```

The Composer distribution is intended for library usage and excludes `ai-provider-for-mistral.php`.

### As a WordPress Plugin

1. Download `ai-provider-for-mistral.zip` from [GitHub Releases](https://github.com/saarnilauri/ai-provider-for-mistral/releases) (do not use GitHub "Source code" archives)
2. Upload the ZIP in WordPress admin via Plugins > Add New Plugin > Upload Plugin
3. Ensure the PHP AI Client plugin is installed and activated
4. Activate the plugin through the WordPress admin

#### Installing with WP-CLI

Use the release ZIP URL from GitHub Releases — **not** the auto-generated `main.zip` source archive, which is missing the bundled dependencies:

```bash
wp plugin install https://github.com/saarnilauri/ai-provider-for-mistral/releases/download/v1.0.1/ai-provider-for-mistral.zip --activate
```

Replace `v1.0.1` with the desired release tag.

## Building the Plugin ZIP

Build a distributable plugin archive locally:

```bash
make dist
# or:
./scripts/build-plugin-zip.sh
```

The ZIP is created at `dist/ai-provider-for-mistral.zip` and includes `ai-provider-for-mistral.php`.

## Testing

Install development dependencies:

```bash
composer install
```

Run unit tests:

```bash
composer test
# or:
composer test:unit
```

Run integration tests (requires `MISTRAL_API_KEY`):

```bash
composer test:integration
```

## Release Workflow

This repository includes a GitHub Actions workflow at `.github/workflows/release-plugin-zip.yml`:

- On tag pushes matching `v*`, it builds `dist/ai-provider-for-mistral.zip`
- For tagged releases, it derives the version from the tag (for example `v0.1.0` -> `0.1.0`) and validates committed metadata:
  - `readme.txt` `Stable tag` must match the tag version
  - `ai-provider-for-mistral.php` `Version` must match the tag version
- If versions do not match, the workflow fails
- It uploads the ZIP as a workflow artifact
- It attaches the ZIP to the GitHub release for that tag

## Usage

### With WordPress

The provider automatically registers itself with the PHP AI Client on the `init` hook. Simply ensure both plugins are active and configure your API key:

```php
// Set your Mistral API key (or use the MISTRAL_API_KEY environment variable)
putenv('MISTRAL_API_KEY=your-api-key');

// Use the provider
$result = AiClient::prompt('Hello, world!')
    ->usingProvider('mistral')
    ->generateTextResult();
```

### As a Standalone Package

```php
use WordPress\AiClient\AiClient;
use SaarniLauri\AiProviderForMistral\Provider\ProviderForMistral;

// Register the provider
$registry = AiClient::defaultRegistry();
$registry->registerProvider(ProviderForMistral::class);

// Set your API key
putenv('MISTRAL_API_KEY=your-api-key');

// Generate text
$result = AiClient::prompt('Explain quantum computing')
    ->usingProvider('mistral')
    ->generateTextResult();

echo $result->toText();
```

### Image Generation

Mistral generates images with its built-in [`image_generation` tool](https://docs.mistral.ai/agents/tools/built-in/image_generation). The provider starts a conversation with that tool and downloads the generated image automatically, without creating an agent:

```php
$result = AiClient::prompt('A red apple on a white background')
    ->usingProvider('mistral')
    ->generateImageResult();

// Get the generated image as base64-encoded PNG
$file = $result->getCandidates()[0]->getMessage()->getParts()[0]->getFile();
$binaryData = base64_decode($file->getBase64Data(), true);
file_put_contents('apple.png', $binaryData);
```

The image generation model is `mistral-medium-image-generation`. It runs on `mistral-medium-latest`. To use an existing Mistral agent instead, pass its ID in the `agent_id` custom option. To use another Mistral model that supports the `image_generation` tool, use the `ai_provider_for_mistral_image_generation_agent_model` filter.

### Text-to-Speech

Mistral's Voxtral TTS models convert text into speech. Choose a voice with `asOutputSpeechVoice()`, using a [preset voice](https://docs.mistral.ai/studio/audio/text-to-speech/voices) or the ID of a voice saved in your workspace. Without a voice, an English preset voice is used.

```php
$file = AiClient::prompt('Your order shipped this morning and should arrive on Thursday.')
    ->usingModel(ProviderForMistral::model('voxtral-mini-tts-3-0'))
    ->asOutputSpeechVoice('voice_485')
    ->convertTextToSpeech();

file_put_contents('order-update.mp3', base64_decode($file->getBase64Data(), true));
```

- **Format:** MP3 by default. Request another format with `asOutputMimeType()`: `audio/wav`, `audio/flac`, `audio/ogg` (Opus), or `audio/pcm` (raw 32-bit float samples at 24 kHz).
- **Voice cloning:** add a short recording to the prompt as an inline audio file, and Mistral narrates the text in that voice for this request only.
- **Long text:** text over 2000 characters is split at paragraph and sentence boundaries, narrated in several requests, and joined into one file. Joining works for MP3 and PCM only, so other formats throw an exception for long text. Change the limit with the `ai_provider_for_mistral_tts_max_text_length` filter.
- **Volume on long text:** Voxtral TTS 3 currently gets quieter over longer passages and jumps back up at each new segment, which Mistral has confirmed as a known limitation. For long-form narration, use `voxtral-mini-tts-2603`. When the provider picks the model, it uses `voxtral-mini-tts-latest`, which points to that model for now.
- **Other options:** pass Mistral parameters such as `expressiveness` or `phoneme_hints` with `usingModelConfig()` custom options. Emotion and pace tags go inline in the text.

### Embeddings

Mistral generates [text embeddings](https://docs.mistral.ai/studio/knowledge-rag/embeddings/text_embeddings) through its `/v1/embeddings` endpoint. One vector comes back per input, in the order the inputs were given.

Always name the embedding model. Vectors are only comparable with other vectors from the same model, so a stored corpus is tied to the model that produced it, and letting the library pick could quietly make new vectors incompatible with the ones already saved.

```php
use SaarniLauri\AiProviderForMistral\Provider\ProviderForMistral;

$embeddings = AiClient::input([
    'The cat sat on the mat.',
    'Kubernetes schedules containers.',
])
    ->usingModel(ProviderForMistral::model('mistral-embed'))
    ->generateEmbeddings();

// 1024 floats per input, from mistral-embed.
count($embeddings[0]->getValues());
```

`mistral-embed` returns a fixed 1024 dimensions. `codestral-embed` is tuned for source code, returns 1536 by default, and is the only Mistral model that accepts a shortened vector:

```php
$embedding = AiClient::input('function add($a, $b) { return $a + $b; }')
    ->usingModel(ProviderForMistral::model('codestral-embed'))
    ->usingDimensions(256)
    ->generateEmbedding();
```

Asking `mistral-embed` for a shortened vector is an error, since it has no such feature.

A shortened vector is not normalised to unit length. A 256-dimension `codestral-embed` vector comes back with a length of about 0.9, so compare shortened vectors with cosine similarity, or renormalise them before using a plain dot product.

`codestral-embed` can also return quantised vectors through its `output_dtype` parameter, which accepts `float` (the default), `int8`, `uint8`, `binary` and `ubinary`. The builder has no method for it, so pass it as a custom option on the model:

```php
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;

$model = ProviderForMistral::model(
    'codestral-embed',
    ModelConfig::fromArray(['customOptions' => ['output_dtype' => 'int8']])
);

$embedding = AiClient::input('function add($a, $b) { return $a + $b; }')
    ->usingModel($model)
    ->usingDimensions(256)
    ->generateEmbedding();
```

`binary` and `ubinary` pack eight dimensions into each integer, so asking for 256 dimensions returns 32 values, and `getDimensions()` reports 32: the number of values returned, not the number of dimensions requested.

The endpoint takes at most 256 inputs per request. Larger inputs are split across several requests automatically and come back as one result, in input order, with the token usage summed. Two limits are left to the API to enforce, because checking them needs Mistral's tokenizer: each input may be at most 8192 tokens, and each request of up to 256 inputs at most about 64k tokens in total. Going over either fails with an error from Mistral asking you to split the input.

Embeddings need PHP AI Client 1.4.0 or newer. WordPress 7.2 bundles 1.5.1, so they work there out of the box. WordPress 7.1 bundles 1.3.1, which has no embedding support at all, so on that release the embedding models are listed without the capability and text, image and speech generation carry on unaffected.

## Supported Models

Available models are dynamically discovered from the Mistral API. This includes text models and, for compatible models, vision and function-calling capabilities. Image generation is supported through the `mistral-medium-image-generation` model, text-to-speech through the Voxtral TTS models such as `voxtral-mini-tts-3-0`, and embeddings through `mistral-embed` and `codestral-embed`. See the [Mistral documentation](https://docs.mistral.ai/) for the full list of available models.

## Configuration

The provider uses the `MISTRAL_API_KEY` environment variable for authentication. You can set this in your environment or via PHP:

```php
putenv('MISTRAL_API_KEY=your-api-key');
```

### Regional Inference (EU or US)

By default requests go to Mistral's global endpoint, `https://api.mistral.ai/v1`, which makes no promise about where inference runs. To keep inference in the EU or the US, define `AI_PROVIDER_FOR_MISTRAL_REGION`, for example in `wp-config.php`:

```php
define('AI_PROVIDER_FOR_MISTRAL_REGION', 'eu'); // https://api.eu.mistral.ai/v1
// or
define('AI_PROVIDER_FOR_MISTRAL_REGION', 'us'); // https://api.us.mistral.ai/v1
```

The same API key works on the regional endpoints. Leaving the constant out, or setting it to `''` or `'global'`, keeps the global endpoint. Any other value is an error: requests fail instead of going to the global endpoint, so a typo cannot send them out of the region.

Things to know before you switch, from [Mistral's regional inference documentation](https://docs.mistral.ai/studio-api/regional-inference):

- **Image generation is not available.** It uses the Conversations API, which the regional endpoints do not serve, so `mistral-medium-image-generation` is not listed. Text generation, function calling, embeddings and text-to-speech work.
- **Only models hosted in the region are listed.** The model list is cached per region, so switching regions fetches it again.
- **It needs a paid API plan.** On a key without one, the regional endpoints list models but answer generation requests with HTTP 402, `You need a subscription to access this API.`, even where the global endpoint works.
- **Regional inference costs more:** Mistral bills it at 1.1 × the list price.
- **Only inference is regional.** Your account, API keys, billing and usage analytics may still be handled outside the region.

## External Services

This plugin connects to the [Mistral AI API](https://api.mistral.ai/v1) to provide AI text generation, image generation, text-to-speech, and embedding capabilities. With `AI_PROVIDER_FOR_MISTRAL_REGION` set, it connects to the regional endpoint instead, `https://api.eu.mistral.ai/v1` or `https://api.us.mistral.ai/v1`.

Data is sent to the Mistral API when your application code makes AI generation requests through the PHP AI Client. The data sent includes your prompts, model configuration, and API key. No data is sent automatically — requests only occur when explicitly triggered by code using the PHP AI Client SDK.

This service is provided by [Mistral AI](https://mistral.ai/):
- [Terms of Service](https://mistral.ai/terms/)
- [Privacy Policy](https://mistral.ai/terms/#privacy-policy)

## License

GPL-2.0-or-later
