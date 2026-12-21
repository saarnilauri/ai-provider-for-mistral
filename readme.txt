=== AI Provider for Mistral ===
Contributors: laurisaarni
Tags: ai, mistral, artificial-intelligence, connector
Requires at least: 6.9
Tested up to: 7.2
Stable tag: 1.4.0
Requires PHP: 7.4
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Independent WordPress AI Client provider for Mistral.

== Description ==

This plugin provides a third-party Mistral integration for the PHP AI Client SDK. It enables WordPress sites to use Mistral models for text generation and related AI capabilities.
It is not affiliated with, endorsed by, or sponsored by Mistral AI.

**Features:**

* Text generation with Mistral models
* Image generation with Mistral Medium (`mistral-medium-image-generation`)
* Text-to-speech with Mistral Voxtral TTS models, including voice cloning from a reference recording
* Text embeddings with mistral-embed and codestral-embed (requires PHP AI Client 1.4.0 or newer)
* Function calling support (for compatible models)
* Vision input support (for compatible models)
* Automatic provider registration

Available models are dynamically discovered from the Mistral API.

**Requirements:**

* PHP 7.4 or higher
* PHP AI Client plugin must be installed and activated
* Mistral API key

== Installation ==

1. Ensure the PHP AI Client plugin is installed and activated
2. Upload the plugin files to `/wp-content/plugins/ai-provider-for-mistral/`
3. Activate the plugin through the 'Plugins' menu in WordPress
4. Configure your Mistral API key via the `MISTRAL_API_KEY` environment variable or constant

== Frequently Asked Questions ==

= How do I get a Mistral API key? =

Visit the [Mistral Console](https://console.mistral.ai/) to create an account and generate an API key.

= Does this plugin work without the PHP AI Client? =

No, this plugin requires the PHP AI Client plugin to be installed and activated. It provides the Mistral-specific implementation that the PHP AI Client uses.

= Can I keep inference in the EU? =

Yes. Add `define( 'AI_PROVIDER_FOR_MISTRAL_REGION', 'eu' );` to `wp-config.php` and requests go to Mistral's EU endpoint, https://api.eu.mistral.ai/v1. Use `'us'` for the US endpoint. The same API key works. Without the constant, requests go to the global endpoint, which makes no promise about where inference runs. Any other value is an error, so a typo cannot send requests out of the region.

Regional endpoints need a paid API plan: on a key without one they answer generation requests with "You need a subscription to access this API." On a regional endpoint image generation is not available, only models hosted in the region are listed, and Mistral bills regional inference at 1.1 times the list price. Only inference is regional: account data, billing and usage analytics may still be handled elsewhere. See https://docs.mistral.ai/studio-api/regional-inference.

== For Developers ==

= Filters =

**`ai_provider_for_mistral_model_sort_callback`**

Filters the comparator used to order Mistral models in the metadata directory. Return any callable with the `usort()` signature `function (ModelMetadata $a, ModelMetadata $b): int`. The default comparator, the directory instance, and the unsorted model list are passed as context, so your filter can delegate to the default for everything except the cases you want to override.

Example — pin `codestral-latest` to the top and fall back to the default order for everything else:

`
add_filter(
    'ai_provider_for_mistral_model_sort_callback',
    function ( callable $default ): callable {
        return function ( $a, $b ) use ( $default ) {
            if ( $a->getId() === 'codestral-latest' ) return -1;
            if ( $b->getId() === 'codestral-latest' ) return 1;
            return $default( $a, $b );
        };
    }
);
`

**`ai_provider_for_mistral_default_voice_id`**

Filters the voice used for text-to-speech when no voice is set with `asOutputSpeechVoice()`. Defaults to the English preset voice `voice_478` for Voxtral TTS 3 models and `gb_jane_neutral` for older models. The model ID is passed as the second argument.

**`ai_provider_for_mistral_tts_max_text_length`**

Filters the maximum number of characters narrated in a single text-to-speech request (default 2000). Longer text is split at paragraph and sentence boundaries and the audio joined into one file, which requires the MP3 or PCM format. The model ID is passed as the second argument.

**`ai_provider_for_mistral_image_generation_agent_model`**

Filters the Mistral model that the image generation agent runs on. Defaults to `mistral-medium-latest`. Use it to switch to another model that supports Mistral's `image_generation` tool. The image generation model ID is passed as the second argument.

== Changelog ==

= n.e.x.t =
* Add regional inference. Define `AI_PROVIDER_FOR_MISTRAL_REGION` as `'eu'` or `'us'` to send requests to Mistral's EU or US endpoint, which keeps inference in that region. Any other value is an error rather than a fall back to the global endpoint. Image generation is not available on the regional endpoints, and they need a paid Mistral API plan.
* Fix the model list showing the same name many times, such as `mistral-medium-latest` once for each of its aliases. Mistral gives every alias of a model the same name, so models that share a name are now shown by their ID.
* Sort the Mistral 5 Flash and Nano models just below Mistral Large, each variant together with its pinned versions. They used to sort below every other chat model.

= 1.4.0 =
* Add text embeddings with `mistral-embed` and `codestral-embed`. Use `generateEmbeddings()` or `generateEmbedding()`, and shorten `codestral-embed` vectors with `usingDimensions()`. Inputs beyond Mistral's limit of 256 per request are split across several requests and returned as one result. Needs PHP AI Client 1.4.0 or newer, which WordPress 7.2 bundles; on WordPress 7.1 the embedding models are listed without the capability.
* Fix image generation failing with "Creating agents is not available for this organization". Mistral has deprecated its Agents API, so images are now generated in a conversation that carries the model and the `image_generation` tool itself, without creating an agent. This also saves one request per image and no longer adds an agent to the Mistral account for every image. Props @evrpress.

= 1.3.2 =
* Fix image generation failing with "Model mistral-medium-2505 is currently not in use". Mistral retired that model, so the image generation model is now `mistral-medium-image-generation`, whose agent runs on `mistral-medium-latest`. Props @saschafoerster.
* New `ai_provider_for_mistral_image_generation_agent_model` filter to choose the model the image generation agent runs on.
* Refresh the cached model list when the plugin is updated, so changes such as the new image generation model show up right away on sites with a persistent object cache.
* Tested with WordPress 7.2.

= 1.3.1 =
* Fix empty responses from reasoning models, such as Magistral, Mistral Large 4, or any model called with a reasoning effort. Their answer is now read from the chunked message content, and their thinking is returned as a thought part.

= 1.3.0 =
* Add text-to-speech with the Mistral Voxtral TTS models, such as Voxtral TTS 3 (`voxtral-mini-tts-3-0`). Use `convertTextToSpeech()` or `generateSpeech()`, choose a voice with `asOutputSpeechVoice()` and a format with `asOutputMimeType()` (MP3, WAV, FLAC, Opus, or PCM).
* Clone a voice for a single request by adding a short audio recording to the prompt.
* Narrate long text in several requests and join the audio into one file.
* New `ai_provider_for_mistral_default_voice_id` and `ai_provider_for_mistral_tts_max_text_length` filters.
* Sort version-numbered model ids (such as `mistral-large-4`) above dated ids (such as `mistral-large-2512`), so the newest models in a family are listed first.
* Only force a tool call on the opening turn of a conversation, so agent loops that replay their transcript as text can get a final answer. A `tool_choice` set through custom options is no longer overwritten. Props @TimVanOnckelen.
* Handle Mistral's `model_length` and `error` finish reasons instead of reporting them as an invalid response. Props @TimVanOnckelen.

= 1.2.1 =
* Fix image generation failing with "Missing the "file_id" key". Mistral now returns generated images as a URL instead of a file ID; both formats are supported.
* Detect the image type from the downloaded data, as Mistral now returns JPEG images.
* Instruct the image generation agent to always generate an image instead of sometimes replying with a follow-up question.
* Include the agent's reply in the error message when no image is returned.

= 1.2.0 =
* Default sort now surfaces flagship Mistral models (Large, Medium, Magistral, Codestral, …) first and sinks legacy open-weights and non-chat models to the bottom.
* New `ai_provider_for_mistral_model_sort_callback` filter lets integrators replace the sort comparator.
* Declare document input modality on all chat models and serialize `{type: "document_url"}` content chunks — document QnA now works through any chat model via a remote URL (upload via the Files API for private documents).
* Declare audio input modality on Voxtral models so the AI Client surfaces them as audio-capable chat models.

= 1.1.1 =
* Fix an issue with the image generation model

= 1.1.0 =
* Refactor to follow wp.org plugin guidelines

= 1.0.2 =
* Add provider description and logo for connector screen

= 1.0.1 =
* Clean up plugin distribution

= 1.0.0 =
* Adjust the tool calling to work with Mistral API.
* Redesign banners and icons

= 0.3.3 =
* Fix image generation model loading when using as a plugin.

= 0.3.2 =
* Add support for image generation
* Fix issue in output schema

= 0.3.1 =
* Add support for output schema

= 0.3.0 =
* Rename plugin to "AI Provider for Mistral" (new slug: ai-provider-for-mistral, new namespace: AiProviderForMistral)
* Throw TokenLimitReachedException when Mistral returns finish_reason "length"

= 0.2.0 =
* Rewrite the plugin to use better naming that reflects that this is independent product and it is not official Mistral product.
* Add unit and integration tests

= 0.1.1 - 0.1.3 =
Improve package / plugin distribution

= 0.1.0 =
* Initial release
* Support for Mistral text generation models
* Function calling support for compatible models
* Vision input support for compatible models

== External services ==

This plugin connects to the Mistral AI API (https://api.mistral.ai/v1) to provide AI text generation, image generation, and text-to-speech capabilities. With `AI_PROVIDER_FOR_MISTRAL_REGION` set, it connects to the regional endpoint instead, https://api.eu.mistral.ai/v1 or https://api.us.mistral.ai/v1.

Data is sent to the Mistral API when your application code makes AI generation requests through the PHP AI Client. The data sent includes your prompts, model configuration, and API key. No data is sent automatically — requests only occur when explicitly triggered by code using the PHP AI Client SDK.

This service is provided by Mistral AI (https://mistral.ai/):
- Terms of Service: https://mistral.ai/terms/
- Privacy Policy: https://mistral.ai/terms/#privacy-policy

== Upgrade Notice ==

= 0.1.0 =
Initial release.
