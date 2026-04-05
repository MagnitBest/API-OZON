<?php
/**
 * OZON Shipments Fetcher - Multiple Accounts
 * Получение необработанных отправлений из двух аккаунтов продавцов
 * Готово для встраивания в Битрикс24
 */

require_once __DIR__ . '/OzonApi.php';

// Конфигурация аккаунтов
$accounts = [
    'elna_ten' => [
        'label'            => 'ЭЛНА ТЭН',
        'client_id'        => '3256211',
        'api_key'          => 'e7a80358-4514-4f2b-8e3b-40f69be3c24b',
        'warehouse_filter' => null, // Без фильтрации по складу
    ],
    'smart_volt' => [
        'label'            => 'УМНЫЙ ВОЛЬТ',
        'client_id'        => '2424637',
        'api_key'          => '30458cd9-a5e7-4749-94ae-e59f00b90880',
        'warehouse_filter' => '1020005000269232', // ID склада ЭЛНА ТЭН
        'warehouse_name'   => 'ЭЛНА ТЭН', // Название склада для отображения
    ],
];

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$accountKey = $_POST['account'] ?? $_GET['account'] ?? 'elna_ten';

// Проверка существования аккаунта
if (!isset($accounts[$accountKey])) {
    $accountKey = 'elna_ten';
}

$currentAccount = $accounts[$accountKey];
$api = new OzonApi($currentAccount['client_id'], $currentAccount['api_key']);

// Обработка AJAX-запросов на скачивание
if ($action === 'download_labels' || $action === 'download_picking') {
    try {
        $shipments = getFilteredShipments($api, $currentAccount);
        
        if (empty($shipments)) {
            http_response_code(404);
            echo json_encode(['error' => 'Необработанные отправления не найдены']);
            exit;
        }
        
        $postingNumbers = array_column($shipments, 'posting_number');
        
        if ($action === 'download_labels') {
            $result = $api->getLabels($postingNumbers);
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="ozon_labels_' . $currentAccount['label'] . '_' . date('Y-m-d_H-i') . '.pdf"');
            echo $result;
            exit;
        }
        
        if ($action === 'download_picking') {
            $result = $api->getPickingList($postingNumbers);
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="ozon_picking_' . $currentAccount['label'] . '_' . date('Y-m-d_H-i') . '.pdf"');
            echo $result;
            exit;
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }
}

// Загрузка списка отправлений для отображения
$shipments = [];
$error = null;
$totalCount = 0;

if ($action === 'load' || $action === '' || $action === 'switch_account') {
    try {
        $shipments = getFilteredShipments($api, $currentAccount);
        $totalCount = count($shipments);
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

/**
 * Получение отправлений с фильтрацией по складу
 */
function getFilteredShipments($api, $account) {
    $shipments = $api->getUnprocessedShipments();
    
    // Применяем фильтрацию по складу, если указан warehouse_filter
    if (!empty($account['warehouse_filter'])) {
        $filteredShipments = [];
        foreach ($shipments as $shipment) {
            // Проверяем соответствие складу
            $warehouseId = $shipment['warehouse_id'] ?? 
                          ($shipment['delivery_method']['warehouse_id'] ?? 
                          ($shipment['analytics_data']['warehouse_id'] ?? null));
            
            if ($warehouseId == $account['warehouse_filter']) {
                $filteredShipments[] = $shipment;
            }
        }
        return $filteredShipments;
    }
    
    return $shipments;
}

// Функция для получения статистики по всем аккаунтам
function getAllAccountsStats($accounts) {
    $stats = [];
    foreach ($accounts as $key => $account) {
        try {
            $api = new OzonApi($account['client_id'], $account['api_key']);
            $shipments = $api->getUnprocessedShipments();
            
            if (!empty($account['warehouse_filter'])) {
                $filtered = [];
                foreach ($shipments as $shipment) {
                    $warehouseId = $shipment['warehouse_id'] ?? 
                                  ($shipment['delivery_method']['warehouse_id'] ?? null);
                    if ($warehouseId == $account['warehouse_filter']) {
                        $filtered[] = $shipment;
                    }
                }
                $stats[$key] = count($filtered);
            } else {
                $stats[$key] = count($shipments);
            }
        } catch (Exception $e) {
            $stats[$key] = 'Ошибка';
        }
    }
    return $stats;
}

$allStats = getAllAccountsStats($accounts);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OZON — Необработанные отправления | <?= htmlspecialchars($currentAccount['label']) ?></title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: Arial, sans-serif; background: #f5f5f5; color: #333; }
        
        .header {
            background: #005bff;
            color: #fff;
            padding: 16px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }
        .header-left h1 { font-size: 18px; font-weight: 700; margin-bottom: 4px; }
        .header-left .label { font-size: 13px; opacity: .8; }
        
        .account-selector {
            background: rgba(255,255,255,0.2);
            padding: 8px 16px;
            border-radius: 8px;
        }
        .account-selector select {
            background: white;
            border: none;
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 14px;
            cursor: pointer;
            margin-left: 8px;
        }
        
        .container { max-width: 1100px; margin: 24px auto; padding: 0 16px; }
        
        .card {
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 1px 4px rgba(0,0,0,.1);
            padding: 20px;
            margin-bottom: 16px;
        }
        
        .actions {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            align-items: center;
        }
        
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 20px;
            border: none;
            border-radius: 6px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            transition: opacity .2s;
        }
        .btn:hover { opacity: .85; }
        .btn-primary   { background: #005bff; color: #fff; }
        .btn-success   { background: #00b800; color: #fff; }
        .btn-warning   { background: #ff6a00; color: #fff; }
        .btn-info      { background: #17a2b8; color: #fff; }
        .btn:disabled  { opacity: .5; cursor: not-allowed; }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 16px;
            margin-bottom: 20px;
        }
        .stat-card {
            background: #f0f4ff;
            border-radius: 8px;
            padding: 16px;
            text-align: center;
            cursor: pointer;
            transition: transform 0.2s, box-shadow 0.2s;
            border: 2px solid transparent;
        }
        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
        }
        .stat-card.active {
            border-color: #005bff;
            background: #e8f0ff;
        }
        .stat-card .num { font-size: 32px; font-weight: 700; color: #005bff; }
        .stat-card .lbl { font-size: 14px; color: #666; margin-top: 8px; font-weight: 500; }
        .stat-card .warehouse { font-size: 11px; color: #888; margin-top: 4px; }
        
        .stats {
            display: flex;
            gap: 20px;
            flex-wrap: wrap;
            margin-bottom: 4px;
        }
        .stat-box {
            background: #f0f4ff;
            border-radius: 8px;
            padding: 14px 20px;
            text-align: center;
            min-width: 120px;
        }
        .stat-box .num { font-size: 28px; font-weight: 700; color: #005bff; }
        .stat-box .lbl { font-size: 12px; color: #666; margin-top: 2px; }
        
        .error-box {
            background: #fff0f0;
            border: 1px solid #ffbaba;
            border-radius: 6px;
            padding: 14px 18px;
            color: #c0392b;
            font-size: 14px;
        }
        
        .success-box {
            background: #f0fff4;
            border: 1px solid #b2dfdb;
            border-radius: 6px;
            padding: 14px 18px;
            color: #1a6b3a;
            font-size: 14px;
        }
        
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th {
            background: #f5f7ff;
            padding: 10px 12px;
            text-align: left;
            border-bottom: 2px solid #e0e6f7;
            font-weight: 600;
            color: #555;
        }
        td { padding: 10px 12px; border-bottom: 1px solid #eee; vertical-align: top; }
        tr:hover td { background: #fafbff; }
        .badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-new      { background: #e8f5e9; color: #2e7d32; }
        .badge-awb_wait { background: #fff3e0; color: #e65100; }
        .badge-default  { background: #ede7f6; color: #4a148c; }
        
        .loading {
            display: none;
            text-align: center;
            padding: 20px;
            color: #666;
        }
        
        .section-title {
            font-size: 15px;
            font-weight: 700;
            margin-bottom: 14px;
            color: #222;
        }
        
        .hint { font-size: 12px; color: #888; margin-top: 6px; }
        
        .filter-badge {
            background: #e3f2fd;
            color: #1976d2;
            padding: 4px 12px;
            border-radius: 16px;
            font-size: 12px;
            display: inline-block;
            margin-left: 10px;
        }
    </style>
</head>
<body>

<div class="header">
    <div class="header-left">
        <h1>📦 OZON Отправления</h1>
        <div class="label">
            <?= htmlspecialchars($currentAccount['label']) ?> · 
            Client ID: <?= htmlspecialchars($currentAccount['client_id']) ?>
            <?php if (!empty($currentAccount['warehouse_filter'])): ?>
                <span class="filter-badge">🏭 Фильтр: <?= htmlspecialchars($currentAccount['warehouse_name'] ?? $currentAccount['warehouse_filter']) ?></span>
            <?php endif; ?>
        </div>
    </div>
    <div class="account-selector">
        <span style="font-size: 13px;">Аккаунт:</span>
        <select id="accountSelect" onchange="switchAccount(this.value)">
            <?php foreach ($accounts as $key => $account): ?>
                <option value="<?= $key ?>" <?= $accountKey === $key ? 'selected' : '' ?>>
                    <?= htmlspecialchars($account['label']) ?> 
                    (<?= isset($allStats[$key]) && is_numeric($allStats[$key]) ? $allStats[$key] : $allStats[$key] ?>)
                </option>
            <?php endforeach; ?>
        </select>
    </div>
</div>

<div class="container">
    
    <?php if ($error): ?>
        <div class="card">
            <div class="error-box">⚠️ Ошибка при получении данных: <strong><?= htmlspecialchars($error) ?></strong></div>
        </div>
    <?php endif; ?>
    
    <!-- Статистика по всем аккаунтам -->
    <div class="stats-grid">
        <?php foreach ($accounts as $key => $account): ?>
            <div class="stat-card <?= $accountKey === $key ? 'active' : '' ?>" onclick="switchAccount('<?= $key ?>')">
                <div class="num">
                    <?php 
                    if (isset($allStats[$key]) && is_numeric($allStats[$key])) {
                        echo $allStats[$key];
                    } else {
                        echo '?';
                    }
                    ?>
                </div>
                <div class="lbl"><?= htmlspecialchars($account['label']) ?></div>
                <?php if (!empty($account['warehouse_filter'])): ?>
                    <div class="warehouse">🏭 Склад: <?= htmlspecialchars($account['warehouse_name'] ?? 'Фильтр') ?></div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
    
    <!-- Детальная статистика по текущему аккаунту -->
    <div class="card">
        <div class="section-title">
            Необработанные отправления 
            <?php if (!empty($currentAccount['warehouse_filter'])): ?>
                <span style="font-size: 12px; font-weight: normal; color: #666;">
                    (отфильтровано по складу <?= htmlspecialchars($currentAccount['warehouse_name'] ?? $currentAccount['warehouse_filter']) ?>)
                </span>
            <?php endif; ?>
        </div>
        <div class="stats">
            <?php
            $byStatus = [];
            foreach ($shipments as $s) {
                $st = $s['status'] ?? 'unknown';
                $byStatus[$st] = ($byStatus[$st] ?? 0) + 1;
            }
            ?>
            <div class="stat-box">
                <div class="num"><?= $totalCount ?></div>
                <div class="lbl">Всего отправлений</div>
            </div>
            <?php foreach ($byStatus as $st => $cnt): ?>
                <div class="stat-box">
                    <div class="num"><?= $cnt ?></div>
                    <div class="lbl"><?= htmlspecialchars($st) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    
    <!-- Кнопки действий -->
    <div class="card">
        <div class="section-title">Скачать документы</div>
        <?php if ($totalCount > 0): ?>
            <div class="actions">
                <button class="btn btn-primary" onclick="downloadFile('download_labels')" id="btn-labels">
                    🏷️ Этикетки (PDF)
                </button>
                <button class="btn btn-success" onclick="downloadFile('download_picking')" id="btn-picking">
                    📋 Лист подбора (PDF)
                </button>
                <button class="btn btn-warning" onclick="location.reload()">
                    🔄 Обновить список
                </button>
            </div>
            <div class="hint">Будут скачаны документы для всех <?= $totalCount ?> необработанных отправлений</div>
        <?php else: ?>
            <div class="success-box">✅ Необработанных отправлений нет — все отправления обработаны.</div>
        <?php endif; ?>
        <div class="loading" id="loading">⏳ Формирование PDF, пожалуйста подождите...</div>
    </div>
    
    <!-- Таблица отправлений -->
    <?php if (!empty($shipments)): ?>
    <div class="card">
        <div class="section-title">Список отправлений (<?= $totalCount ?>)</div>
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Номер отправления</th>
                    <th>Статус</th>
                    <th>Дата отгрузки</th>
                    <th>Метод доставки</th>
                    <th>Склад</th>
                    <th>Товаров</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($shipments as $i => $s):
                    $status       = $s['status'] ?? '';
                    $badgeClass   = match($status) {
                        'awaiting_packaging', 'awaiting_deliver' => 'badge-new',
                        'awaiting_registration' => 'badge-awb_wait',
                        default => 'badge-default',
                    };
                    $itemsCount   = count($s['products'] ?? []);
                    $shipDate     = $s['shipment_date'] ?? $s['in_process_at'] ?? '—';
                    if ($shipDate && $shipDate !== '—') {
                        $shipDate = (new DateTime($shipDate))->format('d.m.Y H:i');
                    }
                    $delivMethod  = $s['delivery_method']['name'] ?? '—';
                    $warehouse    = $s['warehouse_id'] ?? 
                                   ($s['delivery_method']['warehouse_id'] ?? 
                                   ($s['analytics_data']['warehouse_id'] ?? '—'));
                ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <td><strong><?= htmlspecialchars($s['posting_number'] ?? '—') ?></strong></td>
                    <td><span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($status) ?></span></td>
                    <td><?= htmlspecialchars($shipDate) ?></td>
                    <td><?= htmlspecialchars($delivMethod) ?></td>
                    <td><?= htmlspecialchars($warehouse) ?></td>
                    <td><?= $itemsCount ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    
</div>

<script>
function switchAccount(accountKey) {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = '';
    
    const input1 = document.createElement('input');
    input1.type = 'hidden';
    input1.name = 'action';
    input1.value = 'switch_account';
    
    const input2 = document.createElement('input');
    input2.type = 'hidden';
    input2.name = 'account';
    input2.value = accountKey;
    
    form.appendChild(input1);
    form.appendChild(input2);
    document.body.appendChild(form);
    form.submit();
}

function downloadFile(action) {
    const loading = document.getElementById('loading');
    const btnLabels  = document.getElementById('btn-labels');
    const btnPicking = document.getElementById('btn-picking');
    const accountSelect = document.getElementById('accountSelect');
    
    loading.style.display = 'block';
    if (btnLabels) btnLabels.disabled = true;
    if (btnPicking) btnPicking.disabled = true;
    
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = '';
    
    const inputAction = document.createElement('input');
    inputAction.type = 'hidden';
    inputAction.name = 'action';
    inputAction.value = action;
    
    const inputAccount = document.createElement('input');
    inputAccount.type = 'hidden';
    inputAccount.name = 'account';
    inputAccount.value = accountSelect ? accountSelect.value : '<?= $accountKey ?>';
    
    form.appendChild(inputAction);
    form.appendChild(inputAccount);
    document.body.appendChild(form);
    form.submit();
    document.body.removeChild(form);
    
    setTimeout(() => {
        loading.style.display = 'none';
        if (btnLabels) btnLabels.disabled = false;
        if (btnPicking) btnPicking.disabled = false;
    }, 3000);
}
</script>

</body>
</html>