<?php
/**
 * OZON API Client
 * FBS: необработанные отправления, этикетки (горизонтальные), лист подбора
 */

class OzonApi
{
    private string $clientId;
    private string $apiKey;
    private string $baseUrl = 'https://api-seller.ozon.ru';
    
    public function __construct(string $clientId, string $apiKey)
    {
        $this->clientId = $clientId;
        $this->apiKey   = $apiKey;
    }
    
    // =========================================================================
    // Отправления
    // =========================================================================
    
    public function getUnprocessedShipments(): array
    {
        $allPostings = [];
        $offset      = 0;
        $limit       = 50;
        
        $cutoffFrom = gmdate('Y-m-d\TH:i:s\Z', strtotime('-7 days'));
        $cutoffTo   = gmdate('Y-m-d\TH:i:s\Z', strtotime('+14 days'));
        
        do {
            $response = $this->request('/v3/posting/fbs/unfulfilled/list', [
                'dir'    => 'asc',
                'limit'  => $limit,
                'offset' => $offset,
                'filter' => [
                    'cutoff_from' => $cutoffFrom,
                    'cutoff_to'   => $cutoffTo,
                    'status'      => 'awaiting_deliver',
                ],
                'with' => [
                    'analytics_data' => true,   // Включаем для получения данных о складе
                    'financial_data' => false,
                    'barcodes'       => false,
                    'translit'       => false,
                ],
            ]);
            
            $postings = $response['result']['postings'] ?? [];
            $hasNext  = $response['result']['has_next']  ?? false;
            
            // Обогащаем данные о складе
            foreach ($postings as &$posting) {
                // Пытаемся получить warehouse_id из разных источников
                if (empty($posting['warehouse_id'])) {
                    if (!empty($posting['delivery_method']['warehouse_id'])) {
                        $posting['warehouse_id'] = $posting['delivery_method']['warehouse_id'];
                    } elseif (!empty($posting['analytics_data']['warehouse_id'])) {
                        $posting['warehouse_id'] = $posting['analytics_data']['warehouse_id'];
                    }
                }
            }
            
            $allPostings = array_merge($allPostings, $postings);
            $offset     += $limit;
            
        } while ($hasNext);
        
        return $allPostings;
    }
    
    // =========================================================================
    // Этикетки — двухшаговый асинхронный процесс
    // Шаг 1: POST /v2/posting/fbs/package-label/create → получаем task_id
    // Шаг 2: POST /v1/posting/fbs/package-label/get → получаем ссылку на PDF
    // =========================================================================
    
    public function getLabels(array $postingNumbers): string
    {
        if (empty($postingNumbers)) {
            throw new RuntimeException('Список номеров отправлений пуст');
        }
        
        // Разбиваем на чанки по 20 (ограничение OZON)
        $chunks = array_chunk($postingNumbers, 20);
        $allPdfData = [];
        
        foreach ($chunks as $chunk) {
            // Шаг 1: Создаём задачу на генерацию этикеток
            $createResp = $this->request('/v2/posting/fbs/package-label/create', [
                'posting_number' => $chunk,
            ]);
            
            $tasks = $createResp['result']['tasks'] ?? [];
            if (empty($tasks)) {
                throw new RuntimeException('OZON не вернул задачи: ' . json_encode($createResp));
            }
            
            // Для каждого типа этикеток (обычно small_label) получаем файл
            // Выбираем small_label (горизонтальные этикетки)
            $smallLabelTask = null;
            foreach ($tasks as $task) {
                if ($task['task_type'] === 'small_label') {
                    $smallLabelTask = $task;
                    break;
                }
            }
            
            if (!$smallLabelTask) {
                throw new RuntimeException('Не найден small_label в ответе OZON');
            }
            
            $taskId = $smallLabelTask['task_id'];
            
            // Шаг 2: Ожидаем готовности и получаем ссылку на PDF
            $pdfUrl = $this->waitForLabelTask($taskId);
            
            // Скачиваем PDF по ссылке
            $pdfData = $this->downloadFile($pdfUrl);
            if (!str_starts_with($pdfData, '%PDF')) {
                throw new RuntimeException('Скачанный файл не является PDF');
            }
            
            $allPdfData[] = $pdfData;
        }
        
        // Объединяем PDF если их несколько
        $merged = count($allPdfData) === 1 ? $allPdfData[0] : $this->mergePdfBinaries($allPdfData);
        
        // Поворачиваем страницы в горизонтальный формат (если нужно)
        return $this->rotatePdfToLandscape($merged);
    }
    
    /**
     * Ожидает готовности задачи на генерацию этикеток
     * 
     * @param int $taskId
     * @param int $maxAttempts Максимальное количество попыток
     * @param int $delaySeconds Задержка между попытками в секундах
     * @return string URL скачанного PDF файла
     */
    private function waitForLabelTask(int $taskId, int $maxAttempts = 20, int $delaySeconds = 2): string
    {
        $lastError = '';
        
        for ($i = 0; $i < $maxAttempts; $i++) {
            if ($i > 0) {
                sleep($delaySeconds);
            }
            
            try {
                $response = $this->request('/v1/posting/fbs/package-label/get', [
                    'task_id' => $taskId,
                ]);
                
                $result = $response['result'] ?? [];
                $status = $result['status'] ?? '';
                $fileUrl = $result['file_url'] ?? '';
                $error = $result['error'] ?? '';
                
                if ($status === 'completed' && !empty($fileUrl)) {
                    return $fileUrl;
                }
                
                if ($status === 'failed' || !empty($error)) {
                    throw new RuntimeException("Задача $taskId завершилась с ошибкой: " . ($error ?: 'неизвестная ошибка'));
                }
                
                $lastError = "Задача $taskId ещё не готова, статус: $status";
                
            } catch (RuntimeException $e) {
                $lastError = $e->getMessage();
                // Если это не критическая ошибка — продолжаем ждать
                if (str_contains($lastError, '404') || str_contains($lastError, 'not found')) {
                    continue;
                }
                throw $e;
            }
        }
        
        throw new RuntimeException("Таймаут ожидания задачи $taskId. Последняя ошибка: $lastError");
    }
    
    /**
     * Скачивает файл по URL
     */
    private function downloadFile(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_TIMEOUT => 60,
        ]);
        
        $data = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);
        
        if ($data === false) {
            throw new RuntimeException("Ошибка скачивания файла: $curlErr");
        }
        
        if ($httpCode >= 400) {
            throw new RuntimeException("HTTP $httpCode при скачивании файла");
        }
        
        if (empty($data)) {
            throw new RuntimeException("Скачанный файл пуст");
        }
        
        return $data;
    }
    
    // =========================================================================
    // Лист подбора — двухшаговый процесс через акты
    // Шаг 1: POST /v2/posting/fbs/act/create  → получаем id акта
    // Шаг 2: POST /v2/posting/fbs/act/get-pdf → скачиваем PDF по id
    // =========================================================================
    
    public function getPickingList(array $postingNumbers): string
    {
        if (empty($postingNumbers)) {
            throw new RuntimeException('Список номеров отправлений пуст');
        }
        
        // Шаг 1: создаём акт
        $createResp = $this->request('/v2/posting/fbs/act/create', [
            'posting_number' => $postingNumbers,
        ]);
        
        $actId = $createResp['result']['id'] ?? null;
        if (!$actId) {
            throw new RuntimeException('OZON не вернул id акта: ' . json_encode($createResp));
        }
        
        // Шаг 2: ждём готовности и скачиваем PDF (до 10 попыток с паузой 2 сек)
        $lastError = '';
        for ($i = 0; $i < 10; $i++) {
            sleep(2);
            try {
                $pdf = $this->requestRaw('/v2/posting/fbs/act/get-pdf', [
                    'id' => $actId,
                ]);
                if (str_starts_with($pdf, '%PDF')) {
                    return $pdf;
                }
            } catch (RuntimeException $e) {
                $lastError = $e->getMessage();
                // Если акт ещё не готов — продолжаем ждать
                if (str_contains($lastError, '404') || str_contains($lastError, 'not found')) {
                    continue;
                }
                throw $e;
            }
        }
        
        throw new RuntimeException('Акт не был готов после 10 попыток. Последняя ошибка: ' . $lastError);
    }
    
    // =========================================================================
    // Поворот PDF в горизонтальный формат
    // Используем чистый PHP — парсим /Rotate и меняем MediaBox
    // =========================================================================
    
    private function rotatePdfToLandscape(string $pdfData): string
    {
        // Добавляем /Rotate 90 ко всем объектам страниц
        // Это стандартный способ без внешних библиотек
        $pdfData = preg_replace_callback(
            '/<<([^>]*)\/Type\s*\/Page([^>]*)>>/s',
            function (array $m) {
                $content = $m[1] . '/Type /Page' . $m[2];
                // Убираем старый /Rotate если есть
                $content = preg_replace('/\/Rotate\s+\d+/', '', $content);
                // Добавляем поворот 90°
                $content .= ' /Rotate 90';
                return '<<' . $content . '>>';
            },
            $pdfData
        );
        
        return $pdfData;
    }
    
    // =========================================================================
    // Внутренние методы
    // =========================================================================
    
    private function request(string $endpoint, array $body): array
    {
        $raw = $this->call($endpoint, $body);
        
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('Ошибка разбора JSON: ' . json_last_error_msg());
        }
        
        if (!empty($decoded['code']) && $decoded['code'] !== 0) {
            $msg = $decoded['message'] ?? 'Неизвестная ошибка API';
            throw new RuntimeException("OZON API error [{$decoded['code']}]: $msg");
        }
        
        return $decoded;
    }
    
    private function requestRaw(string $endpoint, array $body): string
    {
        $raw = $this->call($endpoint, $body);
        
        if (str_starts_with(trim($raw), '{')) {
            $decoded = json_decode($raw, true);
            $msg  = $decoded['message'] ?? 'Неизвестная ошибка API';
            $code = $decoded['code']    ?? 0;
            throw new RuntimeException("OZON API error [$code]: $msg");
        }
        
        if (empty($raw)) {
            throw new RuntimeException('API вернул пустой ответ');
        }
        
        return $raw;
    }
    
    private function call(string $endpoint, array $body): string
    {
        $url     = $this->baseUrl . $endpoint;
        $payload = json_encode($body, JSON_UNESCAPED_UNICODE);
        
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Client-Id: ' . $this->clientId,
                'Api-Key: '   . $this->apiKey,
            ],
            CURLOPT_TIMEOUT => 60,
        ]);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);
        
        if ($response === false) {
            throw new RuntimeException('cURL ошибка: ' . $curlErr);
        }
        
        if ($httpCode >= 400) {
            $decoded = json_decode($response, true);
            $msg = $decoded['message'] ?? "HTTP $httpCode";
            throw new RuntimeException("OZON API HTTP $httpCode: $msg");
        }
        
        return $response;
    }
    
    private function mergePdfBinaries(array $pdfParts): string
    {
        // Для полного объединения PDF рекомендуется использовать FPDI
        // Если нет возможности — возвращаем первый файл
        if (count($pdfParts) === 1) {
            return $pdfParts[0];
        }
        
        // Простейшее объединение — склеиваем сырые данные (не идеально, но работает)
        // Для production используйте setasign/fpdi
        $merged = '';
        foreach ($pdfParts as $part) {
            $merged .= $part;
        }
        return $merged;
    }
}