<?php

declare(strict_types=1);

/**
 * MCP values from the MCP specification (2025-11-25: the tools, prompts and resources pages), decoded as an MCP client
 * decodes them, into arrays.
 *
 * @return array<string, mixed>
 */
function mcpJson(string $json): array
{
    /** @var array<string, mixed> */
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @return array<string, mixed>
 */
function mcpWeatherTool(): array
{
    return mcpJson(<<<'JSON'
        {
          "name": "get_weather",
          "title": "Weather Information Provider",
          "description": "Get current weather information for a location",
          "inputSchema": {
            "type": "object",
            "properties": {
              "location": {
                "type": "string",
                "description": "City name or zip code"
              }
            },
            "required": ["location"]
          },
          "icons": [
            {
              "src": "https://example.com/weather-icon.png",
              "mimeType": "image/png",
              "sizes": ["48x48"]
            }
          ],
          "execution": {
            "taskSupport": "optional"
          }
        }
        JSON);
}

/**
 * @return array<string, mixed>
 */
function mcpWeatherResult(): array
{
    return mcpJson(<<<'JSON'
        {
          "content": [
            {
              "type": "text",
              "text": "Current weather in New York:\nTemperature: 72°F\nConditions: Partly cloudy"
            }
          ],
          "isError": false
        }
        JSON);
}

/**
 * @return array<string, mixed>
 */
function mcpErrorResult(): array
{
    return mcpJson(<<<'JSON'
        {
          "content": [
            {
              "type": "text",
              "text": "Invalid departure date: must be in the future. Current date is 08/08/2025."
            }
          ],
          "isError": true
        }
        JSON);
}

/**
 * @return array<string, mixed>
 */
function mcpCodeReviewPrompt(): array
{
    return mcpJson(<<<'JSON'
        {
          "description": "Code review prompt",
          "messages": [
            {
              "role": "user",
              "content": {
                "type": "text",
                "text": "Please review this Python code:\ndef hello():\n    print('world')"
              }
            }
          ]
        }
        JSON);
}

/**
 * @return array<string, mixed>
 */
function mcpMainRs(): array
{
    return mcpJson(<<<'JSON'
        {
          "contents": [
            {
              "uri": "file:///project/src/main.rs",
              "mimeType": "text/x-rust",
              "text": "fn main() {\n    println!(\"Hello world!\");\n}"
            }
          ]
        }
        JSON);
}
