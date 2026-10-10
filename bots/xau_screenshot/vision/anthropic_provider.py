from __future__ import annotations

import base64

import anthropic

from bots.xau_screenshot.vision.provider import VisionProviderError, VisionRequest

_FALLBACK_BETA = "server-side-fallback-2026-07-01"


class AnthropicVisionProvider:
    """One Messages API call per screenshot, output constrained to the fact JSON schema."""

    def __init__(
        self,
        model: str,
        effort: str | None = None,
        fallbacks: str | None = None,
        client: anthropic.Anthropic | None = None,
    ) -> None:
        if not model:
            raise VisionProviderError("XAU_VISION_MODEL is not set; run the harness with --list-models to pick one")
        self._model = model
        self._effort = effort
        self._fallbacks = fallbacks
        self._client = client or anthropic.Anthropic()

    @property
    def identity(self) -> str:
        return f"anthropic:{self._model}:{self._effort or 'default'}"

    def describe(self, request: VisionRequest) -> str:
        output_config: dict = {"format": {"type": "json_schema", "schema": request.json_schema}}
        if self._effort:
            output_config["effort"] = self._effort
        params: dict = {
            "model": self._model,
            "max_tokens": 16000,
            "system": request.system_prompt,
            "output_config": output_config,
            "messages": [
                {
                    "role": "user",
                    "content": [
                        {
                            "type": "image",
                            "source": {
                                "type": "base64",
                                "media_type": request.media_type,
                                "data": base64.standard_b64encode(request.image).decode("ascii"),
                            },
                        },
                        {"type": "text", "text": request.user_prompt},
                    ],
                }
            ],
        }

        try:
            if self._fallbacks:
                response = self._client.beta.messages.create(
                    betas=[_FALLBACK_BETA], fallbacks=self._fallbacks, **params
                )
            else:
                response = self._client.messages.create(**params)
        except anthropic.AuthenticationError as e:
            raise VisionProviderError(f"Anthropic authentication failed: {e.message}") from e
        except anthropic.NotFoundError as e:
            raise VisionProviderError(f"Model not found or not available: {self._model}") from e
        except anthropic.RateLimitError as e:
            raise VisionProviderError("Anthropic rate limit hit; retry later") from e
        except anthropic.APIStatusError as e:
            raise VisionProviderError(f"Anthropic API error {e.status_code}: {e.message}") from e
        except anthropic.APIConnectionError as e:
            raise VisionProviderError("Could not reach the Anthropic API") from e

        if response.stop_reason == "refusal":
            raise VisionProviderError("Vision request was declined (refusal)")
        if response.stop_reason == "max_tokens":
            raise VisionProviderError("Vision response truncated (max_tokens)")
        text = next((b.text for b in response.content if b.type == "text"), None)
        if text is None:
            raise VisionProviderError("Vision response contained no JSON text")
        return text


def list_models(client: anthropic.Anthropic | None = None) -> list[str]:
    client = client or anthropic.Anthropic()
    return [m.id for m in client.models.list()]
