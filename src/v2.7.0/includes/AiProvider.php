<?php
/**
 * AI Provider 适配器
 * 支持 OpenAI、Claude、Gemini 及自定义兼容模式
 */

class AiProvider {
    private $provider;

    /** @var string 最近一次流式响应的原始正文样本（诊断用，不含请求头/Key） */
    private $lastStreamBodySample = '';

    /**
     * 兼容“只填 base URL”的常见填法。OpenAI 客户端生态（含 AMD Radeon Cloud 等
     * 各家教程）一律以 base 形式给地址、由客户端补 /chat/completions；而本类直接
     * POST 到所填地址。base 地址会被网关 307 重定向到空体，被误判成“返回格式异常”，
     * 这里统一补全路径，已填完整端点的保持原样。
     */
    private function openAiEndpoint($url) {
        $url = trim((string)$url);
        if ($url === '') {
            return $url;
        }
        $qPos = strpos($url, '?');
        $query = $qPos === false ? '' : substr($url, $qPos);
        $base = $qPos === false ? $url : substr($url, 0, $qPos);
        if (strpos((string)parse_url($base, PHP_URL_PATH), 'chat/completions') !== false) {
            return $url;
        }
        return rtrim($base, '/') . '/chat/completions' . $query;
    }

    /**
     * 同 openAiEndpoint：Claude 协议 base（https://xx 或 https://xx/v1）补全 /v1/messages
     */
    private function claudeEndpoint($url) {
        $url = trim((string)$url);
        if ($url === '') {
            return $url;
        }
        $qPos = strpos($url, '?');
        $query = $qPos === false ? '' : substr($url, $qPos);
        $base = $qPos === false ? $url : substr($url, 0, $qPos);
        $path = (string)parse_url($base, PHP_URL_PATH);
        if (strpos($path, '/messages') !== false) {
            return $url;
        }
        if (substr($path, -3) === '/v1') {
            return rtrim($base, '/') . '/messages' . $query;
        }
        return rtrim($base, '/') . '/v1/messages' . $query;
    }

    /** Gemini 的 base URL 与两种完整动作 URL 共用同一套转换和查询参数规则。 */
    private function geminiEndpoint($apiKey, $stream) {
        $url = trim((string)$this->provider['api_url']);
        // URL fragment 不属于 HTTP 请求目标，不能参与动作路径或查询参数拼接。
        $fragmentPos = strpos($url, '#');
        if ($fragmentPos !== false) {
            $url = substr($url, 0, $fragmentPos);
        }
        $queryPos = strpos($url, '?');
        $rawQuery = $queryPos === false ? '' : substr($url, $queryPos + 1);
        $base = rtrim($queryPos === false ? $url : substr($url, 0, $queryPos), '/');
        $action = $stream ? ':streamGenerateContent' : ':generateContent';
        if (preg_match('/:(?:streamGenerateContent|generateContent)$/i', $base)) {
            $base = preg_replace('/:(?:streamGenerateContent|generateContent)$/i', $action, $base);
        } else {
            $base .= '/models/' . rawurlencode($this->provider['model']) . $action;
        }

        // 保留网关等自定义参数的原始编码；只处理真正的 key/alt 参数，
        // 避免把 xkey 当作认证参数，或把已有 alt=json 与 alt=sse 同时下发。
        $query = [];
        $hasKey = false;
        foreach (explode('&', $rawQuery) as $parameter) {
            if ($parameter === '') continue;
            $pair = explode('=', $parameter, 2);
            $name = urldecode($pair[0]);
            $value = urldecode($pair[1] ?? '');
            if ($name === 'alt' && ($stream || strtolower($value) === 'sse')) continue;
            if ($name === 'key') {
                if ($value === '') continue;
                $hasKey = true;
            }
            $query[] = $parameter;
        }
        if (!$hasKey) $query[] = 'key=' . rawurlencode($apiKey);
        if ($stream) $query[] = 'alt=sse';
        return $base . '?' . implode('&', $query);
    }

    public function __construct(array $provider) {
        // 历史版本曾把 API URL / 模型名按 HTML 转义入库；这些是机器读取的值，
        // 这里统一还原，兼容存量数据（新数据已改为存原文）。
        foreach (['name', 'api_url', 'model', 'response_path'] as $key) {
            if (isset($provider[$key])) {
                $provider[$key] = html_entity_decode((string)$provider[$key], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        $this->provider = $provider;
    }

    /**
     * Provider 基础校验：空地址/空模型原来会一路走到 curl，
     * 报出晦涩的网络错误，这里提前给可操作的中文提示。
     */
    private function validateProvider() {
        $apiUrl = trim((string)($this->provider['api_url'] ?? ''));
        $model = trim((string)($this->provider['model'] ?? ''));
        if ($apiUrl === '') {
            throw new Exception('AI Provider 未配置 API 地址，请到后台「AI 管理」填写');
        }
        $scheme = strtolower((string)(parse_url($apiUrl, PHP_URL_SCHEME) ?: ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new Exception('AI Provider 的 API 地址必须以 http(s) 开头');
        }
        // 阻止管理员把 Provider 指向内网、回环或云元数据地址（SSRF）。
        // 测试替身可能没有该方法，method_exists 保证旧测试仍可离线运行。
        if (method_exists('Security', 'isPublicHttpUrl') && !Security::isPublicHttpUrl($apiUrl)) {
            throw new Exception('AI Provider 的 API 地址必须是公网可访问的 http(s) 地址');
        }
        if ($model === '') {
            throw new Exception('AI Provider 未配置模型名称，请到后台「AI 管理」填写');
        }
    }

    /**
     * 向 AI 发送请求并返回总结文本
     *
     * @param string $content 待总结的文章内容（已清洗截断）
     * @param string $systemPrompt 系统提示词
     * @return string 总结文本
     * @throws Exception
     */
    public function request($content, $systemPrompt) {
        $this->validateProvider();
        $mode = $this->provider['compatibility'] ?? 'openai';
        $apiKey = Security::decrypt($this->provider['api_key'] ?? '');
        if ($apiKey === false || $apiKey === '') {
            throw new Exception('API Key 无效');
        }

        switch ($mode) {
            case 'openai':
                return $this->requestOpenAI($content, $systemPrompt, $apiKey);
            case 'claude':
                return $this->requestClaude($content, $systemPrompt, $apiKey);
            case 'gemini':
                return $this->requestGemini($content, $systemPrompt, $apiKey);
            case 'custom':
                return $this->requestCustom($content, $systemPrompt, $apiKey);
            default:
                throw new Exception('不支持的兼容模式');
        }
    }

    /**
     * 多模态请求：在文本之外附带内联图片（data:image/*;base64,...）
     * 仅支持 OpenAI / Claude / Gemini 兼容模式；自定义模板模式无法安全映射图片结构。
     *
     * @param string $content 文字指令
     * @param string $systemPrompt 系统提示词
     * @param array $images data URL 列表
     * @return string
     * @throws Exception
     */
    public function requestMultimodal($content, $systemPrompt, array $images) {
        $this->validateProvider();
        $mode = $this->provider['compatibility'] ?? 'openai';
        if ($mode === 'custom') {
            throw new Exception('自定义兼容模式暂不支持图片，请改用 OpenAI / Claude / Gemini 兼容模式');
        }

        $apiKey = Security::decrypt($this->provider['api_key'] ?? '');
        if ($apiKey === false || $apiKey === '') {
            throw new Exception('API Key 无效');
        }

        $parts = $this->parseImageDataUrls($images);

        switch ($mode) {
            case 'openai':
                return $this->requestOpenAIMultimodal($content, $systemPrompt, $apiKey, $parts);
            case 'claude':
                return $this->requestClaudeMultimodal($content, $systemPrompt, $apiKey, $parts);
            case 'gemini':
                return $this->requestGeminiMultimodal($content, $systemPrompt, $apiKey, $parts);
            default:
                throw new Exception('不支持的兼容模式');
        }
    }

    /**
     * 解析并校验内联图片。只接受 data URL，避免服务端按外部 URL 抓取造成 SSRF。
     *
     * @return array<int, array{mime: string, data: string}>
     */
    private function parseImageDataUrls(array $images) {
        $parsed = [];
        $allowed = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
        foreach ($images as $image) {
            if (!is_string($image)) continue;
            $image = trim($image);
            if ($image === '') continue;
            if (!preg_match('#^data:(image/[a-zA-Z0-9.+-]+);base64,([A-Za-z0-9+/=\r\n]+)$#', $image, $match)) {
                throw new Exception('图片格式无效：仅支持 data:image/*;base64 形式的内联图片');
            }
            $mime = strtolower($match[1]);
            if ($mime === 'image/jpg') $mime = 'image/jpeg';
            if (!in_array($mime, $allowed, true)) {
                throw new Exception('不支持的图片类型：' . $mime);
            }
            $data = preg_replace('/\s+/', '', $match[2]);
            if ($data === null || $data === '') {
                throw new Exception('图片数据为空');
            }
            if (strlen($data) > 8 * 1024 * 1024) {
                throw new Exception('单张图片过大，请压缩到 6MB 以内再上传');
            }
            $parsed[] = ['mime' => $mime, 'data' => $data];
            if (count($parsed) >= 6) break;
        }
        if (!$parsed) {
            throw new Exception('请至少提供一张图片');
        }
        return $parsed;
    }

    private function requestOpenAIMultimodal($content, $systemPrompt, $apiKey, array $images) {
        $userContent = [['type' => 'text', 'text' => $content !== '' ? $content : '请描述并分析这些图片。']];
        foreach ($images as $image) {
            $userContent[] = [
                'type' => 'image_url',
                'image_url' => ['url' => 'data:' . $image['mime'] . ';base64,' . $image['data']]
            ];
        }

        $payload = [
            'model' => $this->provider['model'],
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userContent]
            ],
            'temperature' => 0.7,
            'max_tokens' => 800
        ];

        $result = Security::httpPostJson(
            $this->openAiEndpoint($this->provider['api_url']),
            $payload,
            ["Authorization: Bearer {$apiKey}"],
            120
        );
        if (!$result['success']) {
            throw new Exception('AI 请求失败: ' . $result['error']);
        }
        $data = json_decode($result['response'], true);
        return $this->extractWithSample($data, 'choices.0.message.content', $result['response']);
    }

    private function requestClaudeMultimodal($content, $systemPrompt, $apiKey, array $images) {
        $blocks = [];
        foreach ($images as $image) {
            $blocks[] = [
                'type' => 'image',
                'source' => ['type' => 'base64', 'media_type' => $image['mime'], 'data' => $image['data']]
            ];
        }
        $blocks[] = ['type' => 'text', 'text' => $content !== '' ? $content : '请描述并分析这些图片。'];

        $payload = [
            'model' => $this->provider['model'],
            'max_tokens' => 800,
            'system' => $systemPrompt,
            'messages' => [
                ['role' => 'user', 'content' => $blocks]
            ]
        ];

        $result = Security::httpPostJson(
            $this->claudeEndpoint($this->provider['api_url']),
            $payload,
            [
                "x-api-key: {$apiKey}",
                "anthropic-version: 2023-06-01"
            ],
            120
        );
        if (!$result['success']) {
            throw new Exception('AI 请求失败: ' . $result['error']);
        }
        $data = json_decode($result['response'], true);
        return $this->extractClaudeText($data, $result['response']);
    }

    private function requestGeminiMultimodal($content, $systemPrompt, $apiKey, array $images) {
        $parts = [];
        foreach ($images as $image) {
            $parts[] = ['inline_data' => ['mime_type' => $image['mime'], 'data' => $image['data']]];
        }
        $parts[] = ['text' => $systemPrompt . "\n\n" . ($content !== '' ? $content : '请描述并分析这些图片。')];

        $payload = [
            'contents' => [
                ['parts' => $parts]
            ],
            'generationConfig' => ['maxOutputTokens' => 800]
        ];

        $result = Security::httpPostJson($this->geminiEndpoint($apiKey, false), $payload, [], 120);
        if (!$result['success']) {
            throw new Exception('AI 请求失败: ' . $result['error']);
        }
        $data = json_decode($result['response'], true);
        return $this->extractWithSample($data, 'candidates.0.content.parts.0.text', $result['response']);
    }

    /**
     * Claude 多模态响应里可能先返回非文本块，按块类型找第一段文本。
     */
    private function extractClaudeText($data, $rawResponse) {
        if (is_array($data) && isset($data['content']) && is_array($data['content'])) {
            foreach ($data['content'] as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'text' && trim((string)($block['text'] ?? '')) !== '') {
                    return trim((string)$block['text']);
                }
            }
        }
        return $this->extractWithSample($data, 'content.0.text', $rawResponse);
    }

    /**
     * 流式请求 AI，每收到一段文本增量就回调 $onDelta
     * 返回完整文本（已拼接）；流式解析一无所获（网关不支持 SSE、返回普通 JSON 等）
     * 时自动降级为一次性请求并整体回放，仍失败则抛出上游异常。
     *
     * @param string $content
     * @param string $systemPrompt
     * @param callable $onDelta function(string $deltaText): void  每次增量回调
     * @return string 完整文本
     * @throws Exception
     */
    public function requestStream($content, $systemPrompt, callable $onDelta) {
        $this->validateProvider();
        $mode = $this->provider['compatibility'] ?? 'openai';
        $apiKey = Security::decrypt($this->provider['api_key'] ?? '');
        if ($apiKey === false || $apiKey === '') {
            throw new Exception('API Key 无效');
        }

        $full = '';
        switch ($mode) {
            case 'openai':
                $full = $this->streamOpenAI($content, $systemPrompt, $apiKey, $onDelta);
                break;
            case 'claude':
                $full = $this->streamClaude($content, $systemPrompt, $apiKey, $onDelta);
                break;
            case 'gemini':
                $full = $this->streamGemini($content, $systemPrompt, $apiKey, $onDelta);
                break;
            case 'custom':
                // 自定义模板模式不支持通用流式解析，直接一次性请求再整体回放
                $full = $this->requestCustom($content, $systemPrompt, $apiKey);
                if ($full !== '') {
                    $onDelta($full);
                }
                return $full;
            default:
                throw new Exception('不支持的兼容模式');
        }

        if (trim($full) !== '') {
            return $full;
        }

        // 流式读完却没解析出任何内容：把上游原始响应样本记入日志，
        // 再降级为一次性请求（拿不到就让它抛出带上游信息的异常）
        if (trim($this->lastStreamBodySample) !== '') {
            error_log('AI stream parsed empty, upstream body sample: ' . $this->lastStreamBodySample);
        }
        $full = $this->request($content, $systemPrompt);
        $onDelta($full);
        return $full;
    }

    /**
     * OpenAI 兼容格式流式请求 /v1/chat/completions (stream=true)
     */
    private function streamOpenAI($content, $systemPrompt, $apiKey, callable $onDelta) {
        $payload = [
            'model' => $this->provider['model'],
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $content]
            ],
            'temperature' => 0.7,
            'max_tokens' => 800,
            'stream' => true,
        ];

        $full = '';
        $streamErr = null;
        $this->streamCurl(
            $this->openAiEndpoint($this->provider['api_url']),
            $payload,
            ["Authorization: Bearer {$apiKey}", 'Accept: text/event-stream'],
            function ($data) use (&$full, &$streamErr, $onDelta) {
                // OpenAI SSE 格式：每行 "data: {json}" 或 "data: [DONE]"
                foreach ($this->parseSseLines($data) as $line) {
                    if ($line === '[DONE]' || $line === '') {
                        continue;
                    }
                    $json = json_decode($line, true);
                    if (!is_array($json)) {
                        continue;
                    }
                    // 错误响应：记录后中断
                    if (isset($json['error'])) {
                        $streamErr = 'AI 返回错误: ' . ($json['error']['message'] ?? '未知错误');
                        return;
                    }
                    $delta = $json['choices'][0]['delta']['content'] ?? '';
                    // reasoning_content 是思考过程，不能作为正文下发或缓存。
                    // 仅思考、无正文的流交由 requestStream() 的非流式重试处理。
                    if ($delta !== '') {
                        $full .= $delta;
                        $onDelta($delta);
                    }
                }
            }
        );

        if ($streamErr !== null) {
            throw new Exception($streamErr);
        }
        return $full;
    }

    /**
     * Anthropic Claude 流式请求 /v1/messages (stream=true)
     */
    private function streamClaude($content, $systemPrompt, $apiKey, callable $onDelta) {
        $payload = [
            'model' => $this->provider['model'],
            'max_tokens' => 800,
            'stream' => true,
            'messages' => [
                ['role' => 'user', 'content' => $systemPrompt . "\n\n" . $content]
            ]
        ];

        $full = '';
        $streamErr = null;
        $this->streamCurl(
            $this->claudeEndpoint($this->provider['api_url']),
            $payload,
            [
                "x-api-key: {$apiKey}",
                'anthropic-version: 2023-06-01',
                'Accept: text/event-stream'
            ],
            function ($data) use (&$full, &$streamErr, $onDelta) {
                // Claude SSE 格式：event: xxx\ndata: {json}
                foreach ($this->parseSseLines($data) as $line) {
                    if ($line === '') {
                        continue;
                    }
                    $json = json_decode($line, true);
                    if (!is_array($json)) {
                        continue;
                    }
                    if (isset($json['type']) && $json['type'] === 'error') {
                        $streamErr = 'AI 返回错误: ' . ($json['error']['message'] ?? '未知错误');
                        return;
                    }
                    // content_block_delta 携带 text 增量
                    if (($json['type'] ?? '') === 'content_block_delta') {
                        $delta = $json['delta']['text'] ?? '';
                        if ($delta !== '') {
                            $full .= $delta;
                            $onDelta($delta);
                        }
                    }
                }
            }
        );

        if ($streamErr !== null) {
            throw new Exception($streamErr);
        }
        return $full;
    }

    /**
     * Google Gemini 流式请求 streamGenerateContent?alt=sse
     */
    private function streamGemini($content, $systemPrompt, $apiKey, callable $onDelta) {
        $url = $this->geminiEndpoint($apiKey, true);

        $payload = [
            'contents' => [
                ['parts' => [['text' => $systemPrompt . "\n\n" . $content]]]
            ],
            'generationConfig' => ['maxOutputTokens' => 800]
        ];

        $full = '';
        $streamErr = null;
        $this->streamCurl(
            $url,
            $payload,
            ['Accept: text/event-stream'],
            function ($data) use (&$full, &$streamErr, $onDelta) {
                foreach ($this->parseSseLines($data) as $line) {
                    if ($line === '') {
                        continue;
                    }
                    $json = json_decode($line, true);
                    if (!is_array($json)) {
                        continue;
                    }
                    if (isset($json['error'])) {
                        $streamErr = 'AI 返回错误: ' . ($json['error']['message'] ?? '未知错误');
                        return;
                    }
                    $delta = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
                    if ($delta !== '') {
                        $full .= $delta;
                        $onDelta($delta);
                    }
                }
            }
        );

        if ($streamErr !== null) {
            throw new Exception($streamErr);
        }
        return $full;
    }

    /**
     * 通用流式 cURL 请求：发送 JSON POST，按 WRITEFUNCTION 回调推送数据
     * 注意：TCP 分包可能把一行 SSE JSON 切成两半，这里只下发以空行结尾的
     * 完整事件，避免半截 JSON 被 parseSseLines 直接丢弃导致“返回为空”。
     */
    private function streamCurl($url, $payload, $headers, callable $onData) {
        if (!function_exists('curl_init')) {
            throw new Exception('cURL 扩展未启用');
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 120);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge([
            'Content-Type: application/json; charset=utf-8',
        ], $headers));

        $httpCode = 0;
        $errBuf = '';
        $eventBuf = '';
        $this->lastStreamBodySample = '';

        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use ($onData, &$errBuf, &$httpCode, &$eventBuf) {
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            // 非 2xx 响应：累积错误内容
            if ($httpCode >= 400) {
                $errBuf .= $chunk;
                return strlen($chunk);
            }
            // 保留开头一段原始正文：流式解析一无所获时据此诊断上游到底返回了什么
            if (strlen($this->lastStreamBodySample) < 600) {
                $this->lastStreamBodySample .= substr($chunk, 0, 600 - strlen($this->lastStreamBodySample));
            }
            // 累积并只下发完整 SSE 事件（以空行结束），半截事件留到下个 chunk
            $eventBuf = str_replace("\r\n", "\n", $eventBuf . $chunk);
            while (($pos = strpos($eventBuf, "\n\n")) !== false) {
                $event = substr($eventBuf, 0, $pos + 2);
                $eventBuf = substr($eventBuf, $pos + 2);
                $onData($event);
            }
            return strlen($chunk);
        });

        curl_exec($ch);
        $curlErr = curl_error($ch);
        $finalCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($httpCode === 0) {
            $httpCode = $finalCode;
        }
        curl_close($ch);

        if ($curlErr) {
            throw new Exception('AI 请求失败: ' . $curlErr);
        }
        // 3xx：不自动跟随重定向（防 Authorization 头泄露到跨域主机），
        // 且重定向空体会让流式解析一无所获，明确报错并提示修正 URL
        if ($httpCode >= 300 && $httpCode < 400) {
            throw new Exception('AI 上游重定向(HTTP ' . $httpCode . ')：请把后台 API URL 填成完整接口端点地址');
        }
        if ($httpCode >= 400) {
            $detail = trim($errBuf) !== '' ? $errBuf : ('HTTP ' . $httpCode);
            throw new Exception('AI 上游错误(HTTP ' . $httpCode . '): ' . $detail);
        }
        // 兜底：上游最后一个事件未以空行结束时补发，避免尾部增量丢失
        if (trim($eventBuf) !== '') {
            $onData($eventBuf);
        }
    }

    /**
     * 解析 SSE 数据块（可能包含多行、不完整行）
     * 仅返回 "data:" 后的内容（去掉前缀），按行返回
     */
    private function parseSseLines($chunk) {
        $lines = [];
        foreach (preg_split('/\r\n|\n|\r/', $chunk) as $line) {
            $line = ltrim($line);
            if ($line === '' || $line[0] === ':') {
                continue; // 空行或注释
            }
            if (stripos($line, 'data:') === 0) {
                $data = substr($line, 5);
                $lines[] = trim($data);
            }
        }
        return $lines;
    }

    /**
     * OpenAI 兼容格式 /v1/chat/completions
     */
    private function requestOpenAI($content, $systemPrompt, $apiKey) {
        $payload = [
            'model' => $this->provider['model'],
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $content]
            ],
            'temperature' => 0.7,
            'max_tokens' => 800
        ];

        // 非流式请求给足超时：长文总结在慢模型/跨境线路上常超过默认 30s，
        // 超时会被 httpPostJson 判为失败并让用户看到“生成失败”。
        $result = Security::httpPostJson(
            $this->openAiEndpoint($this->provider['api_url']),
            $payload,
            ["Authorization: Bearer {$apiKey}"],
            120
        );

        if (!$result['success']) {
            throw new Exception('AI 请求失败: ' . $result['error']);
        }

        $data = json_decode($result['response'], true);
        return $this->extractWithSample($data, 'choices.0.message.content', $result['response']);
    }

    /**
     * Anthropic Claude /v1/messages
     */
    private function requestClaude($content, $systemPrompt, $apiKey) {
        $payload = [
            'model' => $this->provider['model'],
            'max_tokens' => 800,
            'messages' => [
                ['role' => 'user', 'content' => $systemPrompt . "\n\n" . $content]
            ]
        ];

        $result = Security::httpPostJson(
            $this->claudeEndpoint($this->provider['api_url']),
            $payload,
            [
                "x-api-key: {$apiKey}",
                "anthropic-version: 2023-06-01"
            ],
            120
        );

        if (!$result['success']) {
            throw new Exception('AI 请求失败: ' . $result['error']);
        }

        $data = json_decode($result['response'], true);
        return $this->extractWithSample($data, 'content.0.text', $result['response']);
    }

    /**
     * Google Gemini models/{model}:generateContent
     */
    private function requestGemini($content, $systemPrompt, $apiKey) {
        $url = $this->geminiEndpoint($apiKey, false);

        $payload = [
            'contents' => [
                ['parts' => [['text' => $systemPrompt . "\n\n" . $content]]]
            ],
            'generationConfig' => ['maxOutputTokens' => 800]
        ];

        $result = Security::httpPostJson($url, $payload, [], 120);

        if (!$result['success']) {
            throw new Exception('AI 请求失败: ' . $result['error']);
        }

        $data = json_decode($result['response'], true);
        return $this->extractWithSample($data, 'candidates.0.content.parts.0.text', $result['response']);
    }

    /**
     * 自定义模板模式
     * 模板中可用占位符：{model} {api_key} {prompt} {content}
     * 通过 response_path 提取结果
     *
     * 注意：模板本身是 JSON，直接把文章原文 str_replace 进去，
     * 遇到引号/换行就会把 JSON 撑坏（报“不是有效 JSON”）。
     * 这里把四个占位符按 JSON 字符串片段转义后再填入，
     * 模板形如 {"content":"{content}"} 即可正常工作。
     */
    private function requestCustom($content, $systemPrompt, $apiKey) {
        $template = $this->provider['request_template'] ?? '';
        $responsePath = $this->provider['response_path'] ?? '';

        if ($template === '' || $responsePath === '') {
            throw new Exception('自定义模式必须填写请求模板和响应提取路径');
        }

        $jsonEscape = function ($s) {
            $enc = json_encode((string)$s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($enc === false || strlen($enc) < 2) {
                return '';
            }
            return substr($enc, 1, -1);
        };

        $json = str_replace(
            ['{model}', '{api_key}', '{prompt}', '{content}'],
            [$jsonEscape($this->provider['model']), $jsonEscape($apiKey), $jsonEscape($systemPrompt), $jsonEscape($content)],
            $template
        );

        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            throw new Exception('自定义请求模板不是有效 JSON');
        }

        $result = Security::httpPostJson(
            $this->provider['api_url'],
            $payload,
            ["Authorization: Bearer {$apiKey}"],
            120
        );

        if (!$result['success']) {
            throw new Exception('AI 请求失败: ' . $result['error']);
        }

        $data = json_decode($result['response'], true);
        return $this->extractWithSample($data, $responsePath, $result['response']);
    }

    /**
     * extract 的诊断增强版：提取失败时把上游原始响应片段带进异常消息。
     * 兼容模式/模型名/响应路径配错时，服务端错误日志才能看到上游到底返回了什么；
     * 该片段仅进日志，不回显给访客（各 API 入口已按此约定处理）。
     */
    private function extractWithSample($data, $path, $rawResponse) {
        try {
            return $this->extract($data, $path);
        } catch (Throwable $e) {
            $sample = function_exists('mb_substr')
                ? mb_substr(trim((string)$rawResponse), 0, 400, 'UTF-8')
                : substr(trim((string)$rawResponse), 0, 400);
            throw new Exception($e->getMessage() . '；上游响应前400字符: ' . $sample);
        }
    }

    /**
     * 按点分隔路径从数组中提取值
     */
    private function extract($data, $path) {
        if (!is_array($data)) {
            throw new Exception('AI 返回格式异常');
        }

        $keys = explode('.', $path);
        $value = $data;
        foreach ($keys as $key) {
            if (is_array($value) && array_key_exists($key, $value)) {
                $value = $value[$key];
            } else {
                throw new Exception('无法从响应中提取总结内容');
            }
        }

        if (!is_string($value) || trim($value) === '') {
            throw new Exception('AI 返回总结为空');
        }

        return trim($value);
    }
}
