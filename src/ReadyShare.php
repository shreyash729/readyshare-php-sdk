<?php

namespace ReadyShare;

// Define custom exceptions subclassing PHP's standard Exception
class ReadyShareException extends \Exception {}
class ReadyShareAuthError extends ReadyShareException {}
class ReadyShareNotFoundError extends ReadyShareException {}
class ReadyShareNetworkError extends ReadyShareException {}

/**
 * Guesses MIME-type based on file extension.
 * Keeps SDK lightweight with zero dependencies.
 */
function guessMimeType(string $filepath): string {
    $ext = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
    $mimes = [
        'txt' => 'text/plain',
        'html' => 'text/html',
        'css' => 'text/css',
        'js' => 'application/javascript',
        'json' => 'application/json',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'svg' => 'image/svg+xml',
        'pdf' => 'application/pdf',
        'zip' => 'application/zip',
        'tar' => 'application/x-tar',
        'gz' => 'application/gzip',
        'mp3' => 'audio/mpeg',
        'mp4' => 'video/mp4',
        'wav' => 'audio/wav',
        'webm' => 'video/webm',
        'xml' => 'application/xml'
    ];
    return $mimes[$ext] ?? 'application/octet-stream';
}

/**
 * ReadyShare PHP SDK Client.
 */
class ReadyShare {
    private string $apiKey;
    private string $baseUrl;
    private int $timeout;
    private array $headers;

    /**
     * @param string|array $options API key string or configuration options array.
     */
    public function __construct($options = []) {
        $apiKey = '';
        $baseUrl = "https://api.readyshare.app/v1";
        $timeout = 30; // in seconds (matching PHP cURL defaults)

        if (is_string($options)) {
            $apiKey = $options;
        } elseif (is_array($options)) {
            $apiKey = $options['apiKey'] ?? ($options['api_key'] ?? '');
            $optBaseUrl = $options['baseUrl'] ?? ($options['base_url'] ?? null);
            if ($optBaseUrl !== null) {
                $baseUrl = $optBaseUrl;
            }
            if (isset($options['timeout'])) {
                $timeout = (int)$options['timeout'];
            }
        }

        if (empty($apiKey)) {
            throw new ReadyShareAuthError("API Key is required to initialize ReadyShare client");
        }

        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
        $this->headers = [
            "x-api-key: " . $this->apiKey,
            "Authorization: Bearer " . $this->apiKey,
            "User-Agent: PHP-SDK/2.0"
        ];
    }

    /**
     * PSR-4 magic caller to automatically map snake_case to camelCase.
     * This provides 100% API compatibility with Python/JS paradigms.
     */
    public function __call($name, $arguments) {
        $camel = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $name))));
        if (method_exists($this, $camel)) {
            return call_user_func_array([$this, $camel], $arguments);
        }
        throw new \BadMethodCallException("Method '$name' (or alias '$camel') does not exist.");
    }

    /**
     * Internal cURL wrapper to execute API calls with exception transformations.
     */
    private function _request(string $method, string $endpoint, array $options = []): array {
        $url = $this->baseUrl . '/' . ltrim($endpoint, '/');
        $headers = array_merge($this->headers, $options['headers'] ?? []);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);

        // Configure request payloads and JSON encodings
        if (isset($options['json'])) {
            $headers[] = "Content-Type: application/json";
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($options['json']));
        } elseif (isset($options['body'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $options['body']);
        }

        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);

        if (curl_errno($ch)) {
            $errorMsg = curl_error($ch);
            curl_close($ch);
            throw new ReadyShareNetworkError("Network error communicating with ReadyShare: " . $errorMsg);
        }

        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = json_decode($response, true);
        if ($data === null) {
            $data = ['error' => $response];
        }

        if ($statusCode === 401 || $statusCode === 403) {
            throw new ReadyShareAuthError($data['error'] ?? "Unauthorized: Invalid API Key");
        } elseif ($statusCode === 404) {
            throw new ReadyShareNotFoundError($data['error'] ?? "Resource not found");
        } elseif ($statusCode < 200 || $statusCode >= 300) {
            throw new ReadyShareException($data['error'] ?? "API Error " . $statusCode . ": " . $response);
        }

        return $data;
    }

    /**
     * Verifies API credentials connectivity.
     */
    public function validateAuth(): array {
        return $this->_request("POST", "/auth/validate");
    }

    /**
     * Retrieves specific file storage manifest containing chunks.
     */
    private function _fetchManifest(string $fileId): array {
        return $this->_request("GET", "/file/" . $fileId . "/manifest");
    }

    /**
     * Gets metadata details of a file.
     */
    public function getFileInfo(string $fileId): array {
        return $this->_request("GET", "/file/" . $fileId . "/info");
    }

    /**
     * Creates a directory node.
     */
    public function createFolder(string $name, ?string $parentFolder = null): array {
        $payload = ["name" => $name];
        if ($parentFolder !== null) {
            $payload["parent_folder"] = $parentFolder;
        }
        return $this->_request("POST", "/folders", ["json" => $payload]);
    }

    /**
     * Lists folders inside specific node.
     */
    public function listFolders(string $parentFolderId = "root"): array {
        return $this->_request("GET", "/folders/list?parent_folder=" . urlencode($parentFolderId));
    }

    /**
     * Renames a folder node.
     */
    public function renameFolder(string $folderId, string $newName): array {
        try {
            return $this->_request("PATCH", "/folders/" . $folderId . "/rename", ["json" => ["new_name" => $newName]]);
        } catch (ReadyShareException $e) {
            if (strpos($e->getMessage(), "invalidFolderName") !== false) {
                throw new ReadyShareException("Invalid folder name provided.");
            }
            throw $e;
        }
    }

    /**
     * Lists files matching filter options.
     */
    public function listFiles(?string $folderId = null): array {
        $endpoint = $folderId ? "/files/list?folder_id=" . urlencode($folderId) : "/files/list";
        return $this->_request("GET", $endpoint);
    }

    /**
     * Deletes a file node.
     */
    public function deleteFile(string $fileId): array {
        return $this->_request("DELETE", "/files/" . $fileId);
    }

    /**
     * Downloads file, pieces chunks sequentially, triggers callbacks.
     */
    public function downloadFile($fileId, string $downloadDir = ".", ?callable $progressCallback = null): string {
        // Handle options array parameters
        if (is_array($fileId)) {
            $args = $fileId;
            $fileId = $args['fileId'] ?? ($args['file_id'] ?? '');
            $downloadDir = $args['downloadDir'] ?? ($args['download_dir'] ?? '.');
            $progressCallback = $args['progressCallback'] ?? ($args['progress_callback'] ?? null);
        }

        $manifest = $this->_fetchManifest($fileId);
        $filename = $manifest['filename'] ?? "downloaded_file";
        $totalSize = $manifest['total_size'] ?? 0;
        $chunks = $manifest['chunks'] ?? [];

        if (empty($chunks)) {
            throw new ReadyShareNotFoundError("No download chunks found for this file.");
        }

        // Sort chunks by chunk_number
        usort($chunks, function($a, $b) {
            return ($a['chunk_number'] ?? 0) <=> ($b['chunk_number'] ?? 0);
        });

        if (!is_dir($downloadDir)) {
            mkdir($downloadDir, 0777, true);
        }
        $outputFilepath = $downloadDir . '/' . $filename;
        $outFile = fopen($outputFilepath, 'wb');

        if (!$outFile) {
            throw new ReadyShareException("Failed to open local download target file: " . $outputFilepath);
        }

        $downloadedBytesAccumulated = 0;

        try {
            foreach ($chunks as $chunk) {
                $downloadUrl = $chunk['download_url'] ?? null;
                if ($downloadUrl === null) continue;

                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $downloadUrl);
                curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
                curl_setopt($ch, CURLOPT_FILE, $outFile);
                
                // Track progress in real-time
                if ($progressCallback !== null) {
                    curl_setopt($ch, CURLOPT_NOPROGRESS, false);
                    curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function($ch, $dltotal, $dlnow, $ultotal, $ulnow) use ($progressCallback, $totalSize, $downloadedBytesAccumulated) {
                        if ($progressCallback && $dlnow > 0) {
                            $progressCallback($downloadedBytesAccumulated + $dlnow, $totalSize);
                        }
                    });
                }

                $res = curl_exec($ch);

                if (curl_errno($ch)) {
                    $errorMsg = curl_error($ch);
                    curl_close($ch);
                    throw new ReadyShareNetworkError("Failed to download chunk " . ($chunk['chunk_number'] ?? '') . ": " . $errorMsg);
                }

                curl_close($ch);
                $downloadedBytesAccumulated += ($chunk['size'] ?? 0);
            }
        } finally {
            fclose($outFile);
        }

        return $outputFilepath;
    }

    /**
     * Uploads file, partition slicing, multi-provider session tracking.
     */
    public function uploadFile($filepath, string $folderId = "root", ?callable $progressCallback = null): array {
        // Handle options array parameters
        if (is_array($filepath)) {
            $args = $filepath;
            $filepath = $args['filepath'] ?? ($args['file_path'] ?? ($args['path'] ?? ''));
            $folderId = $args['folderId'] ?? ($args['folder_id'] ?? 'root');
            $progressCallback = $args['progressCallback'] ?? ($args['progress_callback'] ?? null);
        }

        if (!file_exists($filepath)) {
            throw new ReadyShareNotFoundError("Local file to upload not found: " . $filepath);
        }

        $filename = basename($filepath);
        $fileSize = filesize($filepath);
        $mimeType = guessMimeType($filepath);

        $initRes = $this->_request("POST", "/files/create", [
            "json" => [
                "filename" => $filename,
                "size" => $fileSize,
                "mimeType" => $mimeType,
                "folderId" => $folderId
            ]
        ]);

        $fileId = $initRes['file_id'];
        $instructions = $initRes['instructions'] ?? [];

        // Sort instructions by chunk_index
        usort($instructions, function($a, $b) {
            return ($a['chunk_index'] ?? 0) <=> ($b['chunk_index'] ?? 0);
        });

        $committedChunks = [];
        $globalOffset = 0;

        foreach ($instructions as $inst) {
            $provider = $inst['provider'] ?? '';
            $chunkSize = $inst['size'] ?? 0;
            $sessionUri = $inst['session_uri'] ?? '';
            $cloudFileId = null;

            // Load exact chunk slice in binary
            $f = fopen($filepath, 'rb');
            fseek($f, $globalOffset);
            $chunkData = fread($f, $chunkSize);
            fclose($f);

            if ($provider === 'google') {
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $sessionUri);
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "PUT");
                curl_setopt($ch, CURLOPT_POSTFIELDS, $chunkData);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    "Content-Type: application/octet-stream",
                    "Content-Length: " . strlen($chunkData)
                ]);

                if ($progressCallback !== null) {
                    curl_setopt($ch, CURLOPT_NOPROGRESS, false);
                    curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function($ch, $dls, $dl, $uls, $ul) use ($progressCallback, $fileSize, $globalOffset) {
                        if ($progressCallback && $ul > 0) {
                            $progressCallback($globalOffset + $ul, $fileSize);
                        }
                    });
                }

                $res = curl_exec($ch);
                if (curl_errno($ch)) {
                    $errorMsg = curl_error($ch);
                    curl_close($ch);
                    throw new ReadyShareNetworkError("Failed to upload Google chunk: " . $errorMsg);
                }
                curl_close($ch);

                $data = json_decode($res, true);
                $cloudFileId = $data['id'] ?? null;

            } elseif ($provider === 'onedrive') {
                $subchunkSize = 200 * 1024 * 1024; // 200MB
                $startPos = 0;

                while ($startPos < $chunkSize) {
                    $endPos = min($startPos + $subchunkSize, $chunkSize);
                    $subLen = $endPos - $startPos;
                    $subData = substr($chunkData, $startPos, $subLen);

                    $ch = curl_init();
                    curl_setopt($ch, CURLOPT_URL, $sessionUri);
                    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "PUT");
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $subData);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, [
                        "Content-Range: bytes " . $startPos . "-" . ($endPos - 1) . "/" . $chunkSize,
                        "Content-Type: application/octet-stream",
                        "Content-Length: " . $subLen
                    ]);

                    $uploadStartPos = $globalOffset + $startPos;
                    if ($progressCallback !== null) {
                        curl_setopt($ch, CURLOPT_NOPROGRESS, false);
                        curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function($ch, $dls, $dl, $uls, $ul) use ($progressCallback, $fileSize, $uploadStartPos) {
                            if ($progressCallback && $ul > 0) {
                                $progressCallback($uploadStartPos + $ul, $fileSize);
                            }
                        });
                    }

                    $res = curl_exec($ch);
                    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    if (curl_errno($ch)) {
                        $errorMsg = curl_error($ch);
                        curl_close($ch);
                        throw new ReadyShareNetworkError("Failed to upload OneDrive subchunk: " . $errorMsg);
                    }
                    curl_close($ch);

                    $startPos = $endPos;
                    if ($statusCode === 200 || $statusCode === 201) {
                        $resJson = json_decode($res, true);
                        $cloudFileId = $resJson['id'] ?? null;
                    }
                }

                if ($cloudFileId === null) {
                    $cloudFileId = "onedrive_upload_complete";
                }

            } elseif ($provider === 'dropbox') {
                $token = $inst['temporary_upload_token'] ?? '';

                if ($chunkSize <= 140 * 1024 * 1024) {
                    $ch = curl_init("https://content.dropboxapi.com/2/files/upload");
                    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $chunkData);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, [
                        "Authorization: Bearer " . $token,
                        "Content-Type: application/octet-stream",
                        "Dropbox-API-Arg: " . json_encode([
                            "path" => "/ReadyShare/" . $filename,
                            "mode" => "add",
                            "autorename" => true,
                            "mute" => false
                        ]),
                        "Content-Length: " . strlen($chunkData)
                    ]);

                    if ($progressCallback !== null) {
                        curl_setopt($ch, CURLOPT_NOPROGRESS, false);
                        curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function($ch, $dls, $dl, $uls, $ul) use ($progressCallback, $fileSize, $globalOffset) {
                            if ($progressCallback && $ul > 0) {
                                $progressCallback($globalOffset + $ul, $fileSize);
                            }
                        });
                    }

                    $res = curl_exec($ch);
                    if (curl_errno($ch)) {
                        $errorMsg = curl_error($ch);
                        curl_close($ch);
                        throw new ReadyShareNetworkError("Failed to upload Dropbox chunk: " . $errorMsg);
                    }
                    curl_close($ch);

                    $data = json_decode($res, true);
                    $cloudFileId = $data['id'] ?? null;

                } else {
                    $DROPBOX_CHUNK_SIZE = 8 * 1024 * 1024; // 8MB

                    // Start session
                    $ch = curl_init("https://content.dropboxapi.com/2/files/upload_session/start");
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, "");
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, [
                        "Authorization: Bearer " . $token,
                        "Content-Type: application/octet-stream",
                        "Content-Length: 0"
                    ]);

                    $res = curl_exec($ch);
                    if (curl_errno($ch)) {
                        $errorMsg = curl_error($ch);
                        curl_close($ch);
                        throw new ReadyShareNetworkError("Failed to start Dropbox session: " . $errorMsg);
                    }
                    curl_close($ch);

                    $startData = json_decode($res, true);
                    $sessionId = $startData['session_id'] ?? '';

                    $dbxOffset = 0;
                    while ($dbxOffset < $chunkSize) {
                        $readLen = min($DROPBOX_CHUNK_SIZE, $chunkSize - $dbxOffset);
                        $subData = substr($chunkData, $dbxOffset, $readLen);

                        $ch = curl_init();
                        curl_setopt($ch, CURLOPT_POST, true);
                        curl_setopt($ch, CURLOPT_POSTFIELDS, $subData);
                        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);

                        $uploadStartPos = $globalOffset + $dbxOffset;
                        if ($progressCallback !== null) {
                            curl_setopt($ch, CURLOPT_NOPROGRESS, false);
                            curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function($ch, $dls, $dl, $uls, $ul) use ($progressCallback, $fileSize, $uploadStartPos) {
                                if ($progressCallback && $ul > 0) {
                                    $progressCallback($uploadStartPos + $ul, $fileSize);
                                }
                            });
                        }

                        if ($dbxOffset + $readLen >= $chunkSize) {
                            // Finish session
                            curl_setopt($ch, CURLOPT_URL, "https://content.dropboxapi.com/2/files/upload_session/finish");
                            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                                "Authorization: Bearer " . $token,
                                "Content-Type: application/octet-stream",
                                "Content-Length: " . strlen($subData),
                                "Dropbox-API-Arg: " . json_encode([
                                    "cursor" => ["session_id" => $sessionId, "offset" => $dbxOffset],
                                    "commit" => [
                                        "path" => "/ReadyShare/" . $filename,
                                        "mode" => "add",
                                        "autorename" => true,
                                        "mute" => false
                                    ]
                                ])
                            ]);
                        } else {
                            // Append session
                            curl_setopt($ch, CURLOPT_URL, "https://content.dropboxapi.com/2/files/upload_session/append_V2");
                            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                                "Authorization: Bearer " . $token,
                                "Content-Type: application/octet-stream",
                                "Content-Length: " . strlen($subData),
                                "Dropbox-API-Arg: " . json_encode([
                                    "cursor" => ["session_id" => $sessionId, "offset" => $dbxOffset]
                                ])
                            ]);
                        }

                        $res = curl_exec($ch);
                        if (curl_errno($ch)) {
                            $errorMsg = curl_error($ch);
                            curl_close($ch);
                            throw new ReadyShareNetworkError("Failed to upload Dropbox session chunk: " . $errorMsg);
                        }
                        curl_close($ch);

                        if ($dbxOffset + $readLen >= $chunkSize) {
                            $data = json_decode($res, true);
                            $cloudFileId = $data['id'] ?? null;
                        }

                        $dbxOffset += $readLen;
                    }
                }
            }

            $globalOffset += $chunkSize;
            $committedChunks[] = [
                "chunk_index" => $inst['chunk_index'],
                "size" => $chunkSize,
                "cloud_file_id" => $cloudFileId,
                "account_id" => $inst['account_id']
            ];
        }

        $commitRes = $this->_request("POST", "/files/" . $fileId . "/commit", [
            "json" => [
                "file_id" => $fileId,
                "chunks" => $committedChunks
            ]
        ]);

        return $commitRes;
    }
}
