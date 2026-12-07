<?php

function getStocksMap(): array
{
    static $stock = null;
    if ($stock === null) $stock = json_decode(file_get_contents('data/stockProfileList.json'), true);
    return $stock;
}

function getDataWithFinmind(PDO $pdo, array $params): ?array
{
    $params['token'] = getenv('FINMIND_TOKEN');
    $apiUrl = "https://api.finmindtrade.com/api/v4/data?" . http_build_query($params);
    try {
        $ch = curl_init($apiUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json'
            ]
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (curl_errno($ch)) throw new RuntimeException("錯誤 無法取得 Finmind {$params['dataset']}");
        if ($httpCode !== 200) throw new RuntimeException("http {$httpCode} 無法取得 Finmind {$params['dataset']}");
        $result = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) throw new RuntimeException('JSON Error: ' . json_last_error_msg());
        return $result;
    } catch (Throwable $e) {
        writeLog($pdo, $params['dataset'], $e->getMessage(), 'Warning');
        return null;
    }
}

// TSE歷史資料更新
function updateAllHistory(PDO $pdo, string $targetDate): void
{
    $start_time = microtime(true);
    writeLog($pdo, 'updateAllHistory', "取得交易日期 [{$targetDate}] 開始更新上市盤後資料", 'start');
    try {
        $historyData = null;
        $instiData = null;
        $marginData = null;
        $SBLTotalData = null;
        $SBLSoldData = null;
        for ($i = 1; $i <= 10; $i++) {
            if (empty($historyData)) $historyData = getHistory($pdo, $targetDate);
            if (empty($instiData)) $instiData = getInsti($pdo, $targetDate);
            if (empty($marginData)) $marginData = getMargin($pdo, $targetDate);
            if (empty($SBLTotalData)) $SBLTotalData = getSBLTotal($pdo, $targetDate);
            if (empty($SBLSoldData)) $SBLSoldData = getSBLSold($pdo, $targetDate);
            if (!empty($historyData) && !empty($instiData) && !empty($marginData) && !empty($SBLTotalData) && !empty($SBLSoldData)) {
                break;
            } else {
                if ($i <= 9) {
                    writeLog($pdo, 'updateAllHistory', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 60秒後重試", 'warning');
                    sleep(60);
                } else {
                    writeLog($pdo, 'updateAllHistory', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 停止重試, 直接寫入現有資料", 'warning');
                }
            }
        }
        if (!checkIfDataPublished($pdo, $targetDate, 'stock_history', 700) && !empty($historyData)) insertHistory($pdo, $targetDate, $historyData);
        if (!checkIfDataPublished($pdo, $targetDate, 'stock_insti', 700) && !empty($instiData)) insertInsti($pdo, $targetDate, $instiData);
        if (!checkIfDataPublished($pdo, $targetDate, 'stock_margin', 700) && !empty($marginData)) insertMargin($pdo, $targetDate, $marginData);
        if (!checkIfDataPublished($pdo, $targetDate, 'stock_sbl_total', 700) && !empty($SBLTotalData)) insertSBLTotal($pdo, $targetDate, $SBLTotalData);
        if (!checkIfDataPublished($pdo, $targetDate, 'stock_sbl_sold', 700) && !empty($SBLSoldData)) insertSBLSold($pdo, $targetDate, $SBLSoldData);
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'updateAllHistory', "更新上市盤後資料結束, 共耗時 {$execution_time} 秒", 'end');
    } catch (Throwable $e) {
        writeLog($pdo, 'updateAllHistory', "上市歷史資料更新失敗，原因：{$e->getMessage()}", 'error');
        throw new RuntimeException("上市歷史資料更新失敗，原因：{$e->getMessage()}");
    }
}

function getHistory(PDO $pdo, string $date): ?array
{
    $url = "https://www.twse.com.tw/exchangeReport/MI_INDEX?response=json&type=ALLBUT0999&date=" . str_replace("-", "", $date);
    for ($i = 0; $i < 3; $i++) {
        $data = fetchUrl($url);
        if (isset($data['stat']) && $data['stat'] === 'OK' && isset($data['tables'])) {
            foreach ($data['tables'] as $v) {
                if (str_contains($v['title'], "每日收盤行情") && is_array($v['data'])) {
                    $stocks = [];
                    foreach ($v['data'] as $v1) {
                        if (preg_match('/^[1-9]\d{3}$/', trim($v1[0]))) $stocks[] = $v1;
                    }
                    return $stocks;
                }
            }
        }
        writeLog($pdo, 'getHistory', "證交所回傳錯誤訊息：" . ($data['msg'] ?? '未知錯誤') . ", 準備執行第 " . ($i + 1) . " 次重試", 'warning');
        sleep(10);
    }
    writeLog($pdo, 'getHistory', '取得 每日收盤行情 執行 3 次失敗,跳過', 'warning');
    return null;
}

function getInsti(PDO $pdo, string $date): ?array
{
    $url = "https://www.twse.com.tw/fund/T86?response=json&selectType=ALL&date=" . str_replace("-", "", $date);
    for ($i = 0; $i < 3; $i++) {
        $data = fetchUrl($url);
        if (isset($data['stat']) && $data['stat'] === 'OK' && isset($data['data']) && isset($data['title'])) {
            if (str_contains($data['title'], "三大法人買賣超日報")) {
                $stocks = [];
                foreach ($data['data'] as $v) {
                    if (preg_match('/^[1-9]\d{3}$/', $v[0])) $stocks[] = $v;
                }
                return $stocks;
            }
        }
        writeLog($pdo, 'getInsti', "證交所回傳錯誤訊息：" . ($data['msg'] ?? '未知錯誤') . ", 準備執行第 " . ($i + 1) . " 次重試", 'warning');
        sleep(10);
    }
    writeLog($pdo, 'getInsti', '取得 三大法人買賣超日報 執行 3 次失敗,跳過', 'warning');
    return null;
}

function getMargin(PDO $pdo, string $date): ?array
{
    $url = "https://www.twse.com.tw/exchangeReport/MI_MARGN?response=json&selectType=ALL&date=" . str_replace("-", "", $date);
    for ($i = 0; $i < 3; $i++) {
        $data = fetchUrl($url);
        if (isset($data['stat']) && $data['stat'] === 'OK' && isset($data['tables']) && is_array($data['tables'])) {
            foreach ($data['tables'] as $v) {
                if (str_contains($v['title'], "融資融券彙總") && is_array($v['data'])) {
                    $stocks = [];
                    foreach ($v['data'] as $row) {
                        if (preg_match('/^[1-9]\d{3}$/', $row[0])) $stocks[] = $row;
                    }
                    return $stocks;
                }
            }
        }
        writeLog($pdo, 'getMargin', "證交所回傳錯誤訊息：" . ($data['msg'] ?? '未知錯誤') . ", 準備執行第 " . ($i + 1) . " 次重試", 'warning');
        sleep(10);
    }
    writeLog($pdo, 'getMargin', '取得 融資融券彙總 執行 3 次失敗,跳過', 'warning');
    return null;
}
function getSBLTotal(PDO $pdo, string $date): ?array
{
    $url = "https://www.twse.com.tw/exchangeReport/TWT72U?response=json&selectType=ALL&date=" . str_replace("-", "", $date);
    for ($i = 0; $i < 3; $i++) {
        $data = fetchUrl($url);
        if (isset($data['stat']) && $data['stat'] === 'OK' && isset($data['data']) && is_array($data['data'])) {
            if (str_contains($data['title'], "證金營業處所借券餘額合計表")) {
                $stocks = [];
                foreach ($data['data'] as $row) {
                    if (preg_match('/^[1-9]\d{3}$/', $row[0]) && $row[8] == '集中市場') $stocks[] = $row;
                }
                return $stocks;
            }
        }
        writeLog($pdo, 'getSBLTotal', "證交所回傳錯誤訊息：" . ($data['msg'] ?? '未知錯誤') . ", 準備執行第 " . ($i + 1) . " 次重試", 'warning');
        sleep(10);
    }
    writeLog($pdo, 'getSBLTotal', '取得 借券餘額合計表 執行 3 次失敗,跳過', 'warning');
    return null;
}
function getSBLSold(PDO $pdo, string $date): ?array
{
    $url = "https://www.twse.com.tw/exchangeReport/TWT93U?response=json&selectType=ALL&date=" . str_replace("-", "", $date);
    for ($i = 0; $i < 3; $i++) {
        $data = fetchUrl($url);
        if (isset($data['stat']) && $data['stat'] === 'OK' && isset($data['data']) && is_array($data['data'])) {
            if (str_contains($data['title'], "信用額度總量管制餘額")) {
                $stocks = [];
                foreach ($data['data'] as $row) {
                    if (preg_match('/^[1-9]\d{3}$/', $row[0])) $stocks[] = $row;
                }
                return $stocks;
            }
        }
        writeLog($pdo, 'getSBLSold', "證交所回傳錯誤訊息：" . ($data['msg'] ?? '未知錯誤') . ", 準備執行第 " . ($i + 1) . " 次重試", 'warning');
        sleep(10);
    }
    writeLog($pdo, 'getSBLSold', '取得 信用額度總量管制餘額 執行 3 次失敗,跳過', 'warning');
    return null;
}

function insertHistory(PDO $pdo, string $targetDate, array $historyData): void
{
    $countHistoryData = count($historyData);
    $start_time = microtime(true);
    $sql = "INSERT INTO stock_history 
            (trade_date, stock_id, open_price, high_price, low_price, close_price, trade_volume, trade_value) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
            open_price = VALUES(open_price),
            high_price = VALUES(high_price),
            low_price = VALUES(low_price),
            close_price = VALUES(close_price),
            trade_volume = VALUES(trade_volume),
            trade_value = VALUES(trade_value)";
    $stmt = $pdo->prepare($sql);
    $pdo->beginTransaction();
    try {
        foreach ($historyData as $row) {
            $clean = function ($v) {
                return str_replace(',', '', $v);
            };
            $stmt->execute([
                $targetDate,
                $row[0],
                (float)$clean($row[5]), // 開盤
                (float)$clean($row[6]), // 最高
                (float)$clean($row[7]), // 最低
                (float)$clean($row[8]), // 收盤
                (int)$clean($row[2]),   // 成交股數
                (int)$clean($row[4])    // 成交金額
            ]);
        }
        $pdo->commit();
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'insertHistory', "{$targetDate} 上市個股日成交 更新完成,共新增 {$countHistoryData} 筆,耗時 {$execution_time} 秒", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        writeLog($pdo, 'insertHistory', "{$targetDate} 上市個股日成交 寫入失敗： {$e->getMessage()}", 'error');
    }
}

function insertInsti(PDO $pdo, string $targetDate, array $instiData): void
{
    $countInstiData = count($instiData);
    $start_time = microtime(true);
    $sql = "INSERT INTO stock_insti 
            (trade_date, stock_id, foreign_buy_sell, trust_buy_sell, dealer_buy_sell, total_buy_sell) 
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
            foreign_buy_sell = VALUES(foreign_buy_sell),
            trust_buy_sell = VALUES(trust_buy_sell),
            dealer_buy_sell = VALUES(dealer_buy_sell),
            total_buy_sell = VALUES(total_buy_sell)";
    $stmt = $pdo->prepare($sql);
    $pdo->beginTransaction();
    try {
        foreach ($instiData as $row) {
            $clean = function ($v) {
                return str_replace(',', '', $v);
            };
            $stmt->execute([
                $targetDate,
                $row[0],
                (int)$clean($row[4]),  // 外資
                (int)$clean($row[10]), // 投信
                (int)$clean($row[11]), // 自營
                (int)$clean($row[18])  // 合計
            ]);
        }
        $pdo->commit();
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'insertInsti', "{$targetDate} 三大法人買賣超 更新完成,共新增 {$countInstiData} 筆,耗時 {$execution_time} 秒", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        writeLog($pdo, 'insertInsti', "{$targetDate} 三大法人買賣超 寫入失敗：{$e->getMessage()}", 'error');
    }
}

function insertMargin(PDO $pdo, string $targetDate, array $marginData): void
{
    $countMarginData = count($marginData);
    $start_time = microtime(true);
    $sql = "INSERT INTO stock_margin 
            (trade_date, stock_id, margin_balance, margin_balance_diff, short_balance, short_balance_diff) 
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
            margin_balance = VALUES(margin_balance),
            margin_balance_diff = VALUES(margin_balance_diff),
            short_balance = VALUES(short_balance),
            short_balance_diff = VALUES(short_balance_diff)";
    $stmt = $pdo->prepare($sql);
    $pdo->beginTransaction();
    try {
        foreach ($marginData as $row) {
            $clean = function ($v) {
                return (int)str_replace(',', '', $v);
            };
            $stmt->execute([
                $targetDate,
                $row[0],
                $clean($row[6]),                 // 融資餘額
                $clean($row[6]) - $clean($row[5]), // 融資增減
                $clean($row[12]),                // 融券餘額
                $clean($row[12]) - $clean($row[11]) // 融券增減
            ]);
        }
        $pdo->commit();
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'insertMargin', "{$targetDate} 融資融券彙總 更新完成,共新增 {$countMarginData} 筆,耗時 {$execution_time} 秒", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        writeLog($pdo, 'insertMargin', "{$targetDate} 融資融券彙總 寫入失敗：{$e->getMessage()}", 'error');
    }
}

function insertSBLTotal(PDO $pdo, string $targetDate, array $SBLTotalData): void
{
    $countSBLTotalData = count($SBLTotalData);
    $start_time = microtime(true);
    $sql = "INSERT INTO stock_sbl_total (trade_date, stock_id, sbl_balance) 
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE sbl_balance = VALUES(sbl_balance)";
    $stmt = $pdo->prepare($sql);
    $pdo->beginTransaction();
    try {
        foreach ($SBLTotalData as $row) {
            $stmt->execute([$targetDate, $row[0], (int)str_replace(',', '', $row[5])]);
        }
        $pdo->commit();
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2); // 取小數點後兩位
        writeLog($pdo, 'insertSBLTotal', "{$targetDate} 借券餘額 更新完成,共新增 {$countSBLTotalData} 筆,耗時 {$execution_time} 秒", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        writeLog($pdo, 'insertSBLTotal', "{$targetDate} 借券餘額 寫入失敗：{$e->getMessage()}", 'error');
    }
}

function insertSBLSold(PDO $pdo, string $targetDate, array $SBLSoldData): void
{
    $countSBLSoldData = count($SBLSoldData);
    $start_time = microtime(true);
    $sql = "INSERT INTO stock_sbl_sold 
            (trade_date, stock_id, sbl_sold_balance, sbl_sold, sbl_return) 
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
            sbl_sold_balance = VALUES(sbl_sold_balance),
            sbl_sold = VALUES(sbl_sold),
            sbl_return = VALUES(sbl_return)";
    $stmt = $pdo->prepare($sql);
    $pdo->beginTransaction();
    try {
        foreach ($SBLSoldData as $row) {
            $clean = function ($v) {
                return (int)str_replace(',', '', $v);
            };
            $stmt->execute([
                $targetDate,
                $row[0],
                $clean($row[12]), // 餘額
                $clean($row[9]),  // 賣出
                $clean($row[10])  // 還券
            ]);
        }
        $pdo->commit();
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'insertSBLSold', "{$targetDate} 借券賣出餘額 更新完成,共新增 {$countSBLSoldData} 筆,耗時 {$execution_time} 秒", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        writeLog($pdo, 'insertSBLSold', "{$targetDate} 借券賣出餘額 寫入失敗：{$e->getMessage()}", 'error');
    }
}

// TPEx歷史資料更新
function updateAllTPExHistory(PDO $pdo, string $targetDate): void
{
    $start_time = microtime(true);
    writeLog($pdo, 'updateAllTPExHistory', "取得交易日期 [{$targetDate}] 開始更新上櫃盤後資料", 'start');
    try {
        $historyData = null;
        $instiData = null;
        $marginData = null;
        $SBLTotalData = null;
        $SBLSoldData = null;
        for ($i = 1; $i <= 10; $i++) {
            if (empty($historyData)) $historyData = getTPExHistory($pdo, $targetDate);
            if (empty($instiData)) $instiData = getTPExInsti($pdo, $targetDate);
            if (empty($marginData)) $marginData = getTPExMargin($pdo, $targetDate);
            if (empty($SBLTotalData)) $SBLTotalData = getTPExSBLTotal($pdo, $targetDate);
            if (empty($SBLSoldData)) $SBLSoldData = getTPExSBLSold($pdo, $targetDate);
            if (!empty($historyData) && !empty($instiData) && !empty($marginData) && !empty($SBLTotalData) && !empty($SBLSoldData)) {
                break;
            } else {
                if ($i <= 9) {
                    writeLog($pdo, 'updateAllTPExHistory', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 60秒後重試", 'warning');
                    sleep(60);
                } else {
                    writeLog($pdo, 'updateAllTPExHistory', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 停止重試, 直接寫入現有資料", 'warning');
                }
            }
        }
        if (!checkIfDataPublished($pdo, $targetDate, 'TPEx_stock_history', 500) && !empty($historyData)) insertTPExHistory($pdo, $targetDate, $historyData);
        if (!checkIfDataPublished($pdo, $targetDate, 'TPEx_stock_insti', 500) && !empty($instiData)) insertTPExInsti($pdo, $targetDate, $instiData);
        if (!checkIfDataPublished($pdo, $targetDate, 'TPEx_stock_margin', 500) && !empty($marginData)) insertTPExMargin($pdo, $targetDate, $marginData);
        if (!checkIfDataPublished($pdo, $targetDate, 'TPEx_stock_sbl_total', 500) && !empty($SBLTotalData)) insertTPExSBLTotal($pdo, $targetDate, $SBLTotalData);
        if (!checkIfDataPublished($pdo, $targetDate, 'TPEx_stock_sbl_sold', 500) && !empty($SBLSoldData)) insertTPExSBLSold($pdo, $targetDate, $SBLSoldData);
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'updateAllTPExHistory', "更新上櫃盤後資料結束, 共耗時 {$execution_time} 秒", 'end');
    } catch (Throwable $e) {
        writeLog($pdo, 'updateAllTPExHistory', "上櫃歷史資料更新失敗，原因：{$e->getMessage()}", 'error');
        throw new RuntimeException("上櫃歷史資料更新失敗，原因：{$e->getMessage()}");
    }
}

function getTPExHistory(PDO $pdo, string $targetDate): ?array
{
    $url = "https://www.tpex.org.tw/openapi/v1/tpex_mainboard_daily_close_quotes";
    for ($i = 0; $i < 3; $i++) {
        $data = fetchUrl($url);
        if (is_array($data) && count($data) > 0) {
            $stocks = [];
            foreach ($data as $row) {
                if (empty($row['SecuritiesCompanyCode']) || !preg_match('/^[1-9]\d{3}$/', $row['SecuritiesCompanyCode'])) continue;
                $stocks[] = $row;
            }
            if (!empty($stocks)) return $stocks;
        }
        writeLog($pdo, 'getTPExHistory', "櫃買中心回傳資料異常, 準備執行第 " . ($i + 1) . " 次重試", 'warning');
        sleep(10);
    }
    writeLog($pdo, 'getTPExHistory', '取得 上櫃每日收盤行情 重試 3 次失敗, 跳過', 'warning');
    return null;
}

function getTPExInsti(PDO $pdo, string $targetDate): ?array
{
    $url = "https://www.tpex.org.tw/openapi/v1/tpex_3insti_daily_trading";
    for ($i = 0; $i < 3; $i++) {
        $data = fetchUrl($url);
        if (is_array($data) && count($data) > 0) {
            $stocks = [];
            foreach ($data as $row) {
                if (empty($row['SecuritiesCompanyCode']) || !preg_match('/^[1-9]\d{3}$/', $row['SecuritiesCompanyCode'])) continue;
                $stocks[] = $row;
            }
            if (!empty($stocks)) return $stocks;
        }
        writeLog($pdo, 'getTPExInsti', "櫃買中心回傳資料異常, 準備執行第 " . ($i + 1) . " 次重試", 'warning');
        sleep(10);
    }
    writeLog($pdo, 'getTPExInsti', '取得 上櫃三大法人買賣超 重試 3 次失敗,跳過', 'warning');
    return null;
}

function getTPExMargin(PDO $pdo, string $targetDate): ?array
{
    $url = "https://www.tpex.org.tw/openapi/v1/tpex_mainboard_margin_balance";
    for ($i = 0; $i < 3; $i++) {
        $data = fetchUrl($url);
        if (is_array($data) && count($data) > 0) {
            $stocks = [];
            foreach ($data as $row) {
                if (empty($row['SecuritiesCompanyCode']) || !preg_match('/^[1-9]\d{3}$/', $row['SecuritiesCompanyCode'])) continue;
                $stocks[] = $row;
            }
            if (!empty($stocks)) return $stocks;
        }
        writeLog($pdo, 'getTPExMargin', "櫃買中心回傳資料異常, 準備執行第 " . ($i + 1) . " 次重試", 'warning');
        sleep(10);
    }
    writeLog($pdo, 'getTPExMargin', '取得 上櫃融資融券 執行3次失敗,跳過', 'warning');
    return null;
}

function getTPExSBLTotal(PDO $pdo, string $date): ?array
{
    $url = "https://www.twse.com.tw/exchangeReport/TWT72U?response=json&selectType=ALL&date=" . str_replace("-", "", $date);
    for ($i = 0; $i < 3; $i++) {
        $data = fetchUrl($url);
        if (isset($data['stat']) && $data['stat'] === 'OK' && isset($data['data']) && is_array($data['data'])) {
            if (str_contains($data['title'], "證金營業處所借券餘額合計表")) {
                $stocks = [];
                foreach ($data['data'] as $row) {
                    if (preg_match('/^[1-9]\d{3}$/', $row[0]) && $row[8] == '櫃檯買賣中心') $stocks[] = $row;
                }
                return $stocks;
            }
        }
        writeLog($pdo, 'getTPExSBLTotal', "證交所回傳錯誤訊息：" . ($data['msg'] ?? '未知錯誤') . ", 準備執行第 " . ($i + 1) . " 次重試", 'warning');
        sleep(10);
    }
    writeLog($pdo, 'getTPExSBLTotal', '取得 借券餘額合計表 執行 3 次失敗,跳過', 'warning');
    return null;
}

function getTPExSBLSold(PDO $pdo, string $targetDate): ?array
{
    $url = "https://www.tpex.org.tw/openapi/v1/tpex_margin_sbl";
    for ($i = 0; $i < 3; $i++) {
        $data = fetchUrl($url);
        if (is_array($data) && count($data) > 0) {
            $stocks = [];
            foreach ($data as $row) {
                if (empty($row['SecuritiesCompanyCode']) || !preg_match('/^[1-9]\d{3}$/', $row['SecuritiesCompanyCode'])) continue;
                $stocks[] = $row;
            }
            if (!empty($stocks)) return $stocks;
        }
        writeLog($pdo, 'getTPExSBLSold', "櫃買中心回傳資料異常, 準備執行第 " . ($i + 1) . " 次重試", 'warning');
        sleep(10);
    }
    writeLog($pdo, 'getTPExSBLSold', '取得 上櫃借券賣出餘額 重試 3 次失敗,跳過', 'warning');
    return null;
}

function insertTPExHistory(PDO $pdo, string $targetDate, array $historyData): void
{
    $countHistoryData = count($historyData);
    $start_time = microtime(true);
    $sql = "INSERT INTO TPEx_stock_history 
            (trade_date, stock_id, open_price, high_price, low_price, close_price, trade_volume, trade_value) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
            open_price = VALUES(open_price),
            high_price = VALUES(high_price),
            low_price = VALUES(low_price),
            close_price = VALUES(close_price),
            trade_volume = VALUES(trade_volume),
            trade_value = VALUES(trade_value)";
    $stmt = $pdo->prepare($sql);
    $pdo->beginTransaction();
    try {
        foreach ($historyData as $row) {
            $clean = function ($v) {
                return str_replace(',', '', $v);
            };
            $stmt->execute([
                $targetDate,
                $row['SecuritiesCompanyCode'],
                (float)$clean($row['Open']), // 開盤
                (float)$clean($row['High']), // 最高
                (float)$clean($row['Low']), // 最低
                (float)$clean($row['Close']), // 收盤
                (int)$clean($row['TradingShares']),   // 成交股數
                (int)$clean($row['TransactionAmount'])    // 成交金額
            ]);
        }
        $pdo->commit();
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'insertTPExHistory', "{$targetDate} 上櫃個股日成交 更新完成,共新增 {$countHistoryData} 筆,耗時 {$execution_time} 秒", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        writeLog($pdo, 'insertTPExHistory', "{$targetDate} 上櫃個股日成交 寫入失敗：{$e->getMessage()}", 'error');
    }
}

function insertTPExInsti(PDO $pdo, string $targetDate, array $instiData): void
{
    $countInstiData = count($instiData);
    $start_time = microtime(true);
    $sql = "INSERT INTO TPEx_stock_insti 
            (trade_date, stock_id, foreign_buy_sell, trust_buy_sell, dealer_buy_sell, total_buy_sell) 
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
            foreign_buy_sell = VALUES(foreign_buy_sell),
            trust_buy_sell = VALUES(trust_buy_sell),
            dealer_buy_sell = VALUES(dealer_buy_sell),
            total_buy_sell = VALUES(total_buy_sell)";
    $stmt = $pdo->prepare($sql);
    $pdo->beginTransaction();
    try {
        foreach ($instiData as $row) {
            $clean = function ($v) {
                return str_replace(',', '', $v);
            };
            $stmt->execute([
                $targetDate,
                $row['SecuritiesCompanyCode'],
                (int)$clean($row['ForeignInvestorsInclude MainlandAreaInvestors-Difference']),  // 外資
                (int)$clean($row['SecuritiesInvestmentTrustCompanies-Difference']), // 投信
                (int)$clean($row['Dealers-Difference']), // 自營
                (int)$clean($row['TotalDifference'])  // 合計
            ]);
        }
        $pdo->commit();
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'insertTPExInsti', "{$targetDate} 上櫃公司 三大法人買賣超 更新完成,共新增 {$countInstiData} 筆,耗時 {$execution_time} 秒", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        writeLog($pdo, 'insertTPExInsti', "{$targetDate} 上櫃公司 三大法人買賣超 寫入失敗：{$e->getMessage()}", 'error');
    }
}

function insertTPExMargin(PDO $pdo, string $targetDate, array $marginData): void
{
    $countMarginData = count($marginData);
    $start_time = microtime(true);
    $sql = "INSERT INTO TPEx_stock_margin 
            (trade_date, stock_id, margin_balance, margin_balance_diff, short_balance, short_balance_diff) 
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
            margin_balance = VALUES(margin_balance),
            margin_balance_diff = VALUES(margin_balance_diff),
            short_balance = VALUES(short_balance),
            short_balance_diff = VALUES(short_balance_diff)";
    $stmt = $pdo->prepare($sql);
    $pdo->beginTransaction();
    try {
        foreach ($marginData as $row) {
            $clean = function ($v) {
                return (int)str_replace(',', '', $v);
            };
            $stmt->execute([
                $targetDate,
                $row['SecuritiesCompanyCode'],
                $clean($row['MarginPurchaseBalance']),                 // 融資餘額
                $clean($row['MarginPurchaseBalance']) - $clean($row['MarginPurchaseBalancePreviousDay']), // 融資增減
                $clean($row['ShortSaleBalance']),                // 融券餘額
                $clean($row['ShortSaleBalance']) - $clean($row['ShortSaleBalancePreviousDay']) // 融券增減
            ]);
        }
        $pdo->commit();
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'insertTPExMargin', "{$targetDate} 上櫃公司 融資融券彙總 更新完成,共新增 {$countMarginData} 筆,耗時 {$execution_time} 秒", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        writeLog($pdo, 'insertTPExMargin', "{$targetDate} 上櫃公司 融資融券彙總 寫入失敗：{$e->getMessage()}", 'error');
    }
}

function insertTPExSBLTotal(PDO $pdo, string $targetDate, array $SBLTotalData): void
{
    $countSBLTotalData = count($SBLTotalData);
    $start_time = microtime(true);
    $sql = "INSERT INTO TPEx_stock_sbl_total (trade_date, stock_id, sbl_balance) 
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE sbl_balance = VALUES(sbl_balance)";
    $stmt = $pdo->prepare($sql);
    $pdo->beginTransaction();
    try {
        foreach ($SBLTotalData as $row) {
            $stmt->execute([$targetDate, $row[0], (int)str_replace(',', '', $row[5])]);
        }
        $pdo->commit();
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'insertTPExSBLTotal', "{$targetDate} 上櫃公司 借券餘額 更新完成,共新增 {$countSBLTotalData} 筆,耗時 {$execution_time} 秒", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        writeLog($pdo, 'insertTPExSBLTotal', "{$targetDate} 上櫃公司 借券餘額 寫入失敗：{$e->getMessage()}", 'error');
    }
}

function insertTPExSBLSold(PDO $pdo, string $targetDate, array $SBLSoldData): void
{
    $countSBLSoldData = count($SBLSoldData);
    $start_time = microtime(true);
    $sql = "INSERT INTO TPEx_stock_sbl_sold 
            (trade_date, stock_id, sbl_sold_balance, sbl_sold, sbl_return) 
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
            sbl_sold_balance = VALUES(sbl_sold_balance),
            sbl_sold = VALUES(sbl_sold),
            sbl_return = VALUES(sbl_return)";
    $stmt = $pdo->prepare($sql);
    $pdo->beginTransaction();
    try {
        foreach ($SBLSoldData as $row) {
            $clean = function ($v) {
                return (int)str_replace(',', '', $v);
            };
            $stmt->execute([
                $targetDate,
                $row['SecuritiesCompanyCode'],
                $clean($row['SecuritiesBorrowingBalanceOfTheMarketDay']), // 券賣餘額
                $clean($row['SecuritiesBorrowingSale']),  // 賣出
                $clean($row['SecuritiesBorrowingReturn'])  // 還券
            ]);
        }
        $pdo->commit();
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'insertSBLSold', "{$targetDate} 上櫃公司 借券賣出餘額 更新完成,共新增 {$countSBLSoldData} 筆,耗時 {$execution_time} 秒", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        writeLog($pdo, 'insertTPExSBLSold', "{$targetDate} 上櫃公司 借券賣出餘額 寫入失敗：{$e->getMessage()}", 'error');
    }
}

// 分析篩選
function generateDailyDashboard(PDO $pdo, string $targetDate, array $table): array
{
    $stocks = null;
    for ($i = 1; $i <= 100; $i++) {
        if ($i !== 1) sleep(60);
        if ($stocks === null) {
            $stocks = returnSqlFetch($pdo, $targetDate, $table, [
                "vma20 > 700000",
                "((trade_volume > vma5 AND vma5 >= vma20) OR (trade_volume > vma20 * 1.3))",
                "yesterday_vol < vma5",
                "ABS(yesterday_close - yesterday_open) / NULLIF(yesterday_open, 0) < 0.03",
                "(yesterday_high - yesterday_low) / NULLIF(yesterday_low, 0) < 0.035",
                "yesterday_close > ma20",
                "((trade_volume < vma20 AND (insti_sum1 / NULLIF(vol_sum1, 0)) > 0.06) OR (trade_volume >= vma20 AND (insti_sum1 / NULLIF(vol_sum1, 0)) > 0.08))",
                "((high10 - low10) / NULLIF(low10, 0)) > 0.05",
                "((close_price - low10) / NULLIF(high10 - low10, 0)) BETWEEN 0.2 AND 0.9",
                "(insti_sum5 / NULLIF(vol_sum5, 0)) > 0.03"
            ]);
        } else {
            break;
        }
    }
    if ($stocks === null) {
        throw new RuntimeException("篩選分析失敗");
    } else {
        $dashboardResults = outputModel($pdo, $stocks);
        $warningCombos = ['出貨警訊', '主升段末端', '趨勢反轉'];
        $dashboardResults = array_values(array_filter(
            $dashboardResults,
            fn($row) => empty(array_intersect($row['matched_combos'] ?? [], $warningCombos))
        ));
        return $dashboardResults;
    }
}

function topPerformingGenerateDailyDashboard(PDO $pdo, string $targetDate, array $table): array
{
    $stocks = null;
    for ($i = 1; $i <= 100; $i++) {
        if ($i !== 1) sleep(60);
        if ($stocks === null) {
            $stocks = returnSqlFetch($pdo, $targetDate, $table, [
                "vma20 > 700000",
                "ma20 IS NOT NULL",
                "ma60 IS NOT NULL"
            ]);
        } else {
            break;
        }
    }
    if ($stocks === null) {
        throw new RuntimeException("排行分析失敗");
    } else {
        $dashboardResults = outputModel($pdo, $stocks);
        return $dashboardResults;
    }
}

function selfSelectGenerateDailyDashboard(PDO $pdo, string $targetDate, array $table, array $code_array = []): array
{
    if (empty($code_array)) return [];
    $safeCodes = array_map(function ($code) use ($pdo) {
        return $pdo->quote($code);
    }, $code_array);
    $inClause = implode(",", $safeCodes);
    $stocks = null;
    for ($i = 1; $i <= 100; $i++) {
        if ($i !== 1) sleep(60);
        if ($stocks === null) {
            $stocks = returnSqlFetch($pdo, $targetDate, $table, [
                "stock_id IN({$inClause})"
            ]);
        } else {
            break;
        }
    }
    if ($stocks === null) {
        throw new RuntimeException("自選分析失敗");
    } else {
        $dashboardResults = outputModel($pdo, $stocks);
        return $dashboardResults;
    }
}

function returnSqlFetch(PDO $pdo, string $targetDate, array $table, array $where): ?array
{
    $cutoffDate = date('Y-m-d', strtotime("{$targetDate} - 108 days"));
    $sql = "
        WITH BaseData AS (
            SELECT
                h.trade_date,
                h.stock_id,
                h.open_price,
                h.high_price,
                h.low_price,
                h.close_price,
                h.trade_volume,

                -- 均線
                AVG(h.close_price) OVER w5  AS ma5,
                AVG(h.close_price) OVER w10 AS ma10,
                AVG(h.close_price) OVER w20 AS ma20,
                AVG(h.close_price) OVER w60 AS ma60,

                -- 均量
                AVG(h.trade_volume) OVER w5  AS vma5,
                AVG(h.trade_volume) OVER w10 AS vma10,
                AVG(h.trade_volume) OVER w20 AS vma20,
                AVG(h.trade_volume) OVER w60 AS vma60,

                -- 區間
                MAX(h.high_price) OVER r10 AS high10,
                MIN(h.low_price)  OVER r10 AS low10,
                MAX(h.high_price) OVER r20 AS high20,
                MIN(h.low_price)  OVER r20 AS low20,

                -- 法人
                COALESCE(i.foreign_buy_sell, 0) AS foreign_buy_sell,
                COALESCE(i.trust_buy_sell, 0)   AS trust_buy_sell,
                COALESCE(i.total_buy_sell, 0)   AS total_buy_sell,

                SUM(COALESCE(i.foreign_buy_sell,0)) OVER s5  AS foreign_sum5,
                SUM(COALESCE(i.foreign_buy_sell,0)) OVER s10 AS foreign_sum10,
                SUM(COALESCE(i.foreign_buy_sell,0)) OVER s20 AS foreign_sum20,
                SUM(COALESCE(i.foreign_buy_sell,0)) OVER s60 AS foreign_sum60,

                SUM(COALESCE(i.trust_buy_sell,0)) OVER s5  AS trust_sum5, 
                SUM(COALESCE(i.trust_buy_sell,0)) OVER s10 AS trust_sum10,
                SUM(COALESCE(i.trust_buy_sell,0)) OVER s20 AS trust_sum20,
                SUM(COALESCE(i.trust_buy_sell,0)) OVER s60 AS trust_sum60,

                COALESCE(i.total_buy_sell, 0) AS insti_sum1,              
                SUM(COALESCE(i.total_buy_sell,0)) OVER s5  AS insti_sum5, 
                SUM(COALESCE(i.total_buy_sell,0)) OVER s10 AS insti_sum10,
                SUM(COALESCE(i.total_buy_sell,0)) OVER s20 AS insti_sum20,
                SUM(COALESCE(i.total_buy_sell,0)) OVER s60 AS insti_sum60,

                h.trade_volume AS vol_sum1,               
                SUM(h.trade_volume) OVER s5  AS vol_sum5, 
                SUM(h.trade_volume) OVER s10 AS vol_sum10,
                SUM(h.trade_volume) OVER s20 AS vol_sum20,

                -- 融資
                COALESCE(m.margin_balance, 0)      AS margin_balance,
                COALESCE(m.margin_balance_diff, 0) AS margin_balance_diff,

                SUM(COALESCE(m.margin_balance_diff,0)) OVER s5  AS margin_balance_diff_sum5,
                SUM(COALESCE(m.margin_balance_diff,0)) OVER s10 AS margin_balance_diff_sum10,
                SUM(COALESCE(m.margin_balance_diff,0)) OVER s20 AS margin_balance_diff_sum20,
                SUM(COALESCE(m.margin_balance_diff,0)) OVER s60 AS margin_balance_diff_sum60,

                -- 借券
                COALESCE(st.sbl_balance, 0) AS sbl_total,
                COALESCE(ss.sbl_sold_balance, 0) AS sbl_sold_balance,
                (COALESCE(ss.sbl_sold,0) - COALESCE(ss.sbl_return,0)) AS net_sbl,

                SUM(COALESCE(ss.sbl_sold,0) - COALESCE(ss.sbl_return,0)) OVER s5  AS net_sbl_sum5,
                SUM(COALESCE(ss.sbl_sold,0) - COALESCE(ss.sbl_return,0)) OVER s10 AS net_sbl_sum10,
                SUM(COALESCE(ss.sbl_sold,0) - COALESCE(ss.sbl_return,0)) OVER s20 AS net_sbl_sum20,
                SUM(COALESCE(ss.sbl_sold,0) - COALESCE(ss.sbl_return,0)) OVER s60 AS net_sbl_sum60,

                -- 昨日
                LAG(h.open_price)   OVER lagw AS yesterday_open,
                LAG(h.high_price)   OVER lagw AS yesterday_high,
                LAG(h.low_price)    OVER lagw AS yesterday_low,
                LAG(h.close_price)  OVER lagw AS yesterday_close,
                LAG(h.trade_volume) OVER lagw AS yesterday_vol

            FROM {$table[0]} h
            LEFT JOIN {$table[1]} i      ON h.stock_id = i.stock_id AND h.trade_date = i.trade_date
            LEFT JOIN {$table[2]} m     ON h.stock_id = m.stock_id AND h.trade_date = m.trade_date
            LEFT JOIN {$table[3]} st ON h.stock_id = st.stock_id AND h.trade_date = st.trade_date
            LEFT JOIN {$table[4]} ss  ON h.stock_id = ss.stock_id AND h.trade_date = ss.trade_date

            WINDOW
                lagw AS (PARTITION BY h.stock_id ORDER BY h.trade_date),
                w5   AS (PARTITION BY h.stock_id ORDER BY h.trade_date ROWS BETWEEN 5 PRECEDING AND 1 PRECEDING),
                w10  AS (PARTITION BY h.stock_id ORDER BY h.trade_date ROWS BETWEEN 10 PRECEDING AND 1 PRECEDING),
                w20  AS (PARTITION BY h.stock_id ORDER BY h.trade_date ROWS BETWEEN 20 PRECEDING AND 1 PRECEDING),
                w60  AS (PARTITION BY h.stock_id ORDER BY h.trade_date ROWS BETWEEN 60 PRECEDING AND 1 PRECEDING),
                r10  AS (PARTITION BY h.stock_id ORDER BY h.trade_date ROWS BETWEEN 9 PRECEDING AND CURRENT ROW),
                r20  AS (PARTITION BY h.stock_id ORDER BY h.trade_date ROWS BETWEEN 19 PRECEDING AND CURRENT ROW),
                s5   AS (PARTITION BY h.stock_id ORDER BY h.trade_date ROWS BETWEEN 4 PRECEDING AND CURRENT ROW),
                s10  AS (PARTITION BY h.stock_id ORDER BY h.trade_date ROWS BETWEEN 9 PRECEDING AND CURRENT ROW),
                s20  AS (PARTITION BY h.stock_id ORDER BY h.trade_date ROWS BETWEEN 19 PRECEDING AND CURRENT ROW),
                s60  AS (PARTITION BY h.stock_id ORDER BY h.trade_date ROWS BETWEEN 59 PRECEDING AND CURRENT ROW)
        ),
        NumberedData AS (
            SELECT
                *,
                ROW_NUMBER() OVER(PARTITION BY stock_id ORDER BY trade_date) AS rn_all,
                ROW_NUMBER() OVER(PARTITION BY stock_id, (foreign_buy_sell > 0) ORDER BY trade_date) AS rn_foreign,
                ROW_NUMBER() OVER(PARTITION BY stock_id, (trust_buy_sell > 0) ORDER BY trade_date) AS rn_trust
            FROM BaseData
        ),
        FeatureData AS (
            SELECT
                *,
                LAG(ma5)  OVER(PARTITION BY stock_id ORDER BY trade_date) AS prev_ma5,
                LAG(ma10) OVER(PARTITION BY stock_id ORDER BY trade_date) AS prev_ma10,
                LAG(ma20) OVER(PARTITION BY stock_id ORDER BY trade_date) AS prev_ma20,
                LAG(ma60) OVER(PARTITION BY stock_id ORDER BY trade_date) AS prev_ma60,
                CASE WHEN foreign_buy_sell > 0 THEN ROW_NUMBER() OVER(PARTITION BY stock_id, (rn_all - rn_foreign) ORDER BY trade_date) ELSE 0 END AS foreign_streak_days,
                CASE WHEN trust_buy_sell > 0   THEN ROW_NUMBER() OVER(PARTITION BY stock_id, (rn_all - rn_trust)   ORDER BY trade_date) ELSE 0 END AS trust_streak_days
            FROM NumberedData
        )
        SELECT *
        FROM FeatureData
        WHERE trade_date >= :cutoffDate AND trade_date = :targetDatereplaceHere;";
    $replaceStr = "";
    foreach ($where as $whereStr) {
        $replaceStr .= " AND {$whereStr}";
    }
    $sql = str_replace('replaceHere', $replaceStr, $sql);
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            'cutoffDate' => $cutoffDate,
            'targetDate' => $targetDate
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?? [];
    } catch (Throwable $e) {
        echo $e->getMessage();
        return null;
    }
}

// 批次取得股票股東資料並分析
// 每檔最多取 targetDate 以前最近 8 筆週資料
// 避免 outputModel() 逐檔查詢造成 N+1 SQL Query
function getBatchShareholderAnalysis(PDO $pdo, array $stockIds, string $targetDate): array
{
    if (empty($stockIds)) return [];
    // =========================================================
    // 1. 整理股票代號
    // =========================================================
    $stockIds = array_values(array_unique(array_filter($stockIds)));
    if (empty($stockIds)) return [];
    $placeholders = implode(',', array_fill(0, count($stockIds), '?'));
    // =========================================================
    // 2. 一次取得所有股票最近股東資料
    //    每檔最多取得 targetDate 以前最近 8 筆週資料
    // =========================================================
    $sql = "
        SELECT stock_id, trade_date, shareholder_count, total_shares
        FROM (
            SELECT
                stock_id,
                trade_date,
                shareholder_count,
                total_shares,
                ROW_NUMBER() OVER (
                    PARTITION BY stock_id
                    ORDER BY trade_date DESC
                ) AS rn
            FROM stock_shareholder
            WHERE stock_id IN ({$placeholders})
              AND trade_date <= ?
        ) t
        WHERE rn <= 8
        ORDER BY stock_id, trade_date ASC
    ";
    $stmt = $pdo->prepare($sql);
    $params = array_merge($stockIds, [$targetDate]);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // =========================================================
    // 3. 依股票分類
    // =========================================================
    $grouped = [];
    foreach ($rows as $row) {
        $stockId = (string)$row['stock_id'];
        $grouped[$stockId][] = [
            'trade_date' => $row['trade_date'],
            'shareholder_count' => (int)$row['shareholder_count'],
            'total_shares' => (int)$row['total_shares']
        ];
    }
    // =========================================================
    // 4. 建立所有股票預設結果
    // =========================================================
    $results = [];
    foreach ($stockIds as $stockId) {
        $results[(string)$stockId] = [
            'trend' => 'neutral',
            'label' => '資料不足',
            'score' => 0,
            'latest_change' => null,
            'latest_change_percent' => null,
            'period_change' => null,
            'period_change_percent' => null,
            'average_lots_change_percent' => null,
            'consecutive_up' => 0,
            'consecutive_down' => 0,
            'down_streak_level' => 'none',
            'data_count' => 0,
            'analysis_period_weeks' => 8
        ];
    }
    // =========================================================
    // 5. 逐檔分析
    // =========================================================
    foreach ($grouped as $stockId => $shareholderRows) {
        $history = [];
        foreach ($shareholderRows as $index => $row) {
            $shareholderCount = (int)$row['shareholder_count'];
            $totalShares = (int)$row['total_shares'];
            $averageLots = $shareholderCount > 0 ? round(($totalShares / $shareholderCount) / 1000, 2) : null;
            $previous = $shareholderRows[$index - 1] ?? null;
            $change = null;
            $changePercent = null;
            if ($previous) {
                $previousCount = (int)$previous['shareholder_count'];
                $change = $shareholderCount - $previousCount;
                if ($previousCount > 0) $changePercent = round(($change / $previousCount) * 100, 2);
            }
            $history[] = [
                'trade_date' => $row['trade_date'],
                'shareholder_count' => $shareholderCount,
                'total_shares' => $totalShares,
                'average_lots' => $averageLots,
                'change' => $change,
                'change_percent' => $changePercent
            ];
        }
        $analysis = [
            'trend' => 'neutral',
            'label' => '資料不足',
            'score' => 0,
            'latest_change' => null,
            'latest_change_percent' => null,
            'period_change' => null,
            'period_change_percent' => null,
            'average_lots_change_percent' => null,
            'consecutive_up' => 0,
            'consecutive_down' => 0,
            'down_streak_level' => 'none',
            'data_count' => count($history),
            'analysis_period_weeks' => 8
        ];
        if (count($history) < 2) {
            $results[$stockId] = $analysis;
            continue;
        }
        // =====================================================
        // 最新資料
        // =====================================================
        $latest = end($history);
        $previous = $history[count($history) - 2];
        $first = $history[0];
        // -----------------------------------------------------
        // 最新一週變化
        // -----------------------------------------------------
        $analysis['latest_change'] = $latest['shareholder_count'] - $previous['shareholder_count'];
        if ($previous['shareholder_count'] > 0) {
            $analysis['latest_change_percent'] = round(($analysis['latest_change'] / $previous['shareholder_count']) * 100, 2);
        }
        // -----------------------------------------------------
        // 整段期間變化
        // -----------------------------------------------------
        $analysis['period_change'] = $latest['shareholder_count'] - $first['shareholder_count'];
        if ($first['shareholder_count'] > 0) {
            $analysis['period_change_percent'] = round(($analysis['period_change'] / $first['shareholder_count']) * 100, 2);
        }
        // -----------------------------------------------------
        // 平均持股變化
        // -----------------------------------------------------
        if ($first['average_lots'] !== null && $first['average_lots'] > 0 && $latest['average_lots'] !== null) {
            $analysis['average_lots_change_percent'] = round((($latest['average_lots'] - $first['average_lots']) / $first['average_lots']) * 100, 2);
        }
        // =====================================================
        // 連續增加 / 減少
        // =====================================================
        $consecutiveUp = 0;
        $consecutiveDown = 0;
        for ($i = count($history) - 1; $i > 0; $i--) {
            $currentCount = $history[$i]['shareholder_count'];
            $previousCount = $history[$i - 1]['shareholder_count'];
            if ($currentCount > $previousCount) {
                if ($consecutiveDown > 0) break;
                $consecutiveUp++;
            } elseif ($currentCount < $previousCount) {
                if ($consecutiveUp > 0) break;
                $consecutiveDown++;
            } else {
                break;
            }
        }
        $downStreakLevel = 'none';
        if ($consecutiveDown >= 6) {
            $downStreakLevel = 'long';
        } elseif ($consecutiveDown >= 4) {
            $downStreakLevel = 'medium';
        } elseif ($consecutiveDown >= 2) {
            $downStreakLevel = 'short';
        }
        $analysis['consecutive_up'] = $consecutiveUp;
        $analysis['consecutive_down'] = $consecutiveDown;
        $analysis['down_streak_level'] = $downStreakLevel;
        // =====================================================
        // 股東籌碼評分 最大 ±6
        // =====================================================
        $score = 0;
        // 最新週
        if ($analysis['latest_change_percent'] !== null) {
            if ($analysis['latest_change_percent'] <= -1) {
                $score += 1;
            } elseif ($analysis['latest_change_percent'] >= 1) {
                $score -= 1;
            }
        }
        // 期間變化
        if ($analysis['period_change_percent'] !== null) {
            if ($analysis['period_change_percent'] <= -3) {
                $score += 2;
            } elseif ($analysis['period_change_percent'] >= 3) {
                $score -= 2;
            }
        }
        if ($consecutiveDown >= 2) $score += 2; // 連續集中
        if ($consecutiveUp >= 2) $score -= 2;   // 連續分散
        if ($analysis['average_lots_change_percent'] !== null) {    // 平均持股
            if ($analysis['average_lots_change_percent'] >= 3) {
                $score += 1;
            } elseif ($analysis['average_lots_change_percent'] <= -3) {
                $score -= 1;
            }
        }
        $score = max(-6, min(6, $score));
        $analysis['score'] = $score;
        // =====================================================
        // 狀態分類
        // =====================================================
        if ($score >= 4) {
            $analysis['trend'] = 'bullish';
            $analysis['label'] = '籌碼明顯集中';
        } elseif ($score >= 2) {
            $analysis['trend'] = 'slightly_bullish';
            $analysis['label'] = '籌碼偏集中';
        } elseif ($score <= -4) {
            $analysis['trend'] = 'bearish';
            $analysis['label'] = '籌碼明顯分散';
        } elseif ($score <= -2) {
            $analysis['trend'] = 'slightly_bearish';
            $analysis['label'] = '籌碼偏分散';
        } else {
            $analysis['trend'] = 'neutral';
            $analysis['label'] = '籌碼中性';
        }
        $results[$stockId] = $analysis;
    }
    return $results;
}

/**
 * 均線操作策略分類（純函式，方便單元測試）
 * 注意：ma / prevMa 皆「不含當日」（SQL: n PRECEDING AND 1 PRECEDING）
 * 邊界：bia10 >= 8（且乖離上升）→ 加速；>= 5 → 偏離；< -2 / < -4 → 回踩
 */
function classifyMaStrategy(float $close, float $ma5, float $ma10, float $ma20, float $prevMa5, float $prevMa10, float $prevMa20, float $bia10, float $prevBia10): string
{
    $bullishAlignment = $close > $ma5 && $ma5 > $ma10 && $ma10 > $ma20;
    $maRising = $ma5 > $prevMa5 && $ma10 > $prevMa10 && $ma20 > $prevMa20;
    // 回踩情境不要求 MA5 上彎：深度拉回時 MA5 通常最先轉彎
    $midRising = $ma10 > $prevMa10 && $ma20 > $prevMa20;
    $bia10Rising = $bia10 > $prevBia10;

    // 1. 多頭排列 + 均線上彎（close > MA10，BIAS10 必為正）
    if ($bullishAlignment && $maRising) {
        if ($bia10 >= 8 && $bia10Rising) return '主升段加速';
        if ($bia10 >= 5) return '均線偏離';
        return '沿均線';
    }
    // 2. 中期均線上彎、站上 MA20、股價低於 MA10 超過 2%
    if ($midRising && $close > $ma20 && $bia10 < -2) {
        if ($bia10 < -4) return $bia10Rising ? '回踩接回' : '深度回踩';
        return '回踩觀察'; // -4 <= bia10 < -2
    }
    // 3. 三條均線全上彎且站上 MA20（沿用原行為）
    if ($maRising && $close > $ma20) {
        return $bia10 >= 5 ? '均線偏離' : '均線上彎';
    }
    // 4. 均線走弱
    if ($ma20 < $prevMa20) return '均線轉弱';
    // 5. 其他
    return '均線盤整';
}

function outputModel(PDO $pdo, array $sqlFetch): array
{
    $stocksMap = getStocksMap();
    // =========================================================
    // 批次取得本次分析股票的股東籌碼資料
    // =========================================================
    $stockIds = [];
    $targetDate = null;
    foreach ($sqlFetch as $row) {
        if (!empty($row['stock_id'])) $stockIds[] = (string)$row['stock_id'];
        if ($targetDate === null && !empty($row['trade_date'])) $targetDate = $row['trade_date'];
    }
    $shareholderAnalysisMap = [];
    if (!empty($stockIds) && $targetDate !== null) {
        $shareholderAnalysisMap = getBatchShareholderAnalysis($pdo, $stockIds, $targetDate);
    }
    $profile = [];
    $sqlProfile = "SELECT * FROM stock_profile WHERE stock_type != 'ETF'";
    $stmtProfile = $pdo->prepare($sqlProfile);
    $stmtProfile->execute();
    foreach ($stmtProfile->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $profile[$row['stock_id']]['industry'] = trim($row['industry']);
    }
    $sqlSub_industry = "SELECT * FROM stock_sub_industry";
    $stmtSub_industry = $pdo->prepare($sqlSub_industry);
    $stmtSub_industry->execute();
    foreach ($stmtSub_industry->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $profile[$row['stock_id']]['sub_industry'][] = trim($row['sub_industry']);
    }
    $sqlConcept = "SELECT * FROM stock_concept";
    $stmtConcept = $pdo->prepare($sqlConcept);
    $stmtConcept->execute();
    foreach ($stmtConcept->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $profile[$row['stock_id']]['concept'][] = trim($row['concept']);
    }
    $dashboardResults = [];
    foreach ($sqlFetch as $s) {
        // =========================
        // Shareholder Analysis
        // =========================
        $shareholderAnalysis =
            $shareholderAnalysisMap[(string)$s['stock_id']] ?? [
                'trend' => 'neutral',
                'label' => '資料不足',
                'score' => 0,
                'latest_change' => null,
                'latest_change_percent' => null,
                'period_change' => null,
                'period_change_percent' => null,
                'average_lots_change_percent' => null,
                'consecutive_up' => 0,
                'consecutive_down' => 0,
                'data_count' => 0
            ];
        // =========================
        // Base Numbers
        // =========================
        $open  = (float)$s['open_price'];
        $high  = (float)$s['high_price'];
        $low  = (float)$s['low_price'];
        $close = (float)$s['close_price'];
        $yOpen  = (float)$s['yesterday_open'];
        $yHigh  = (float)$s['yesterday_high'];
        $yLow  = (float)$s['yesterday_low'];
        $yClose = (float)$s['yesterday_close'];
        $ma5  = (float)$s['ma5'];
        $ma10 = (float)$s['ma10'];
        $ma20 = (float)$s['ma20'];
        $ma60 = (float)$s['ma60'];
        $prevMa5  = (float)$s['prev_ma5'];
        $prevMa10 = (float)$s['prev_ma10'];
        $prevMa20 = (float)$s['prev_ma20'];
        $prevMa60 = (float)$s['prev_ma60'];
        $vma5  = (float)$s['vma5'];
        $vma10  = (float)$s['vma10'];
        $vma20 = (float)$s['vma20'];
        $vma60 = (float)$s['vma60'];
        $volRatio = ($s['yesterday_vol'] > 0) ? ($s['trade_volume'] / $s['yesterday_vol']) : 0;
        $rank10 = ($s['high10'] - $s['low10']) != 0 ? (($close - $s['low10']) / ($s['high10'] - $s['low10']) * 100) : 0;
        $rank20 = ($s['high20'] - $s['low20']) != 0 ? (($close - $s['low20']) / ($s['high20'] - $s['low20']) * 100) : 0;
        $amp10 = ($s['low10'] != 0) ? (($s['high10'] - $s['low10']) / $s['low10'] * 100) : 0;
        $amp20 = ($s['low20'] != 0) ? (($s['high20'] - $s['low20']) / $s['low20'] * 100) : 0;
        $bia5  = $ma5 ? (($close - $ma5) / $ma5 * 100) : 0;
        $bia10 = $ma10 ? (($close - $ma10) / $ma10 * 100) : 0;
        $bia20 = $ma20 ? (($close - $ma20) / $ma20 * 100) : 0;
        $bia60 = $ma60 ? (($close - $ma60) / $ma60 * 100) : 0;
        $prevBia10 = $prevMa10 ? (($yClose - $prevMa10) / $prevMa10 * 100) : 0;
        $con1 = $s['vol_sum1'] ? ($s['insti_sum1'] / $s['vol_sum1'] * 100) : 0;
        $con5 = $s['vol_sum5'] ? ($s['insti_sum5'] / $s['vol_sum5'] * 100) : 0;
        $con10 = $s['vol_sum10'] ? ($s['insti_sum10'] / $s['vol_sum10'] * 100) : 0;
        $con20 = $s['vol_sum20'] ? ($s['insti_sum20'] / $s['vol_sum20'] * 100) : 0;
        $squeeze = $vma20 ? ($s['sbl_sold_balance'] / $vma20) : 0;
        $bullet = $vma20 ? (($s['sbl_total'] - $s['sbl_sold_balance']) / $vma20) : 0;
        // =========================
        // Signal Containers
        // =========================
        $signals = [
            'trend' => [],
            'momentum' => [],
            'chip' => [],
            'risk' => [],
            'structure' => []
        ];
        $addSignal = function (string $group, bool $condition, string $tag, int $score) use (&$signals): void {
            if ($condition) $signals[$group][$tag] = $score;
        };
        // =========================
        // Trend
        // =========================
        if ($close > $ma5 && $ma5 > $ma10 && $ma10 > $ma20) {
            $addSignal('trend', true, '多頭排列', 15);
        } else {
            $addSignal('trend', $close > $ma20, '站上月線', 4);
            $addSignal('trend', $close > $ma60, '站上季線', 6);
        }
        $addSignal('trend', $ma5 > $prevMa5 && $ma10 > $prevMa10 && $ma20 > $prevMa20, '均線上彎', 10);
        $addSignal('trend', $close > $ma20 && $yClose <= $prevMa20, '首次站上月線', 8);
        $addSignal('trend', $close > $ma60 && $yClose <= $prevMa60, '首次站上季線', 10);
        // =========================
        // Momentum
        // =========================
        if ($volRatio > 1.5 && $close > $yHigh) {
            $addSignal('momentum', true, '爆量突破', 20);
            if (($close / max($yClose, 0.01)) > 1.03 && $volRatio > 1.3) {
                $addSignal('momentum', true, '價量齊揚', 5);
            }
        } elseif (($close / max($yClose, 0.01)) > 1.03 && $volRatio > 1.3) {
            $addSignal('momentum', true, '價量齊揚', 10);
        }
        // =========================
        // Chip
        // =========================
        $addSignal('chip', $con5 > 15, '法人集中', 12);
        if ($s['foreign_streak_days'] >= 2 && $s['trust_streak_days'] >= 2) {
            $addSignal('chip', true, '土洋合力', 14);
        } elseif ($s['trust_streak_days'] >= 3) {
            $addSignal('chip', true, '投信連買', 12);
        } elseif ($s['foreign_streak_days'] >= 3) {
            $addSignal('chip', true, '外資連買', 10);
        }
        $addSignal('chip', $s['margin_balance_diff'] < 0 && $close >= $yClose, '融資減肥', 6);
        // =====================================================
        // 股東籌碼
        // 週資料，權重低於法人與融資資料
        // =====================================================
        if ($shareholderAnalysis['trend'] === 'bullish') {
            $addSignal('chip', true, '股東明顯減少', 8);
        } elseif (($shareholderAnalysis['consecutive_down'] ?? 0) >= 2) {
            $addSignal('chip', true, '股東持續減少', 5);
        } elseif ($shareholderAnalysis['trend'] === 'slightly_bullish') {
            $addSignal('chip', true, '股東人數下降', 4);
        }
        $addSignal('chip', $shareholderAnalysis['average_lots_change_percent'] !== null && $shareholderAnalysis['average_lots_change_percent'] >= 3, '平均持股增加', 3);
        // =========================
        // Structure
        // =========================
        $addSignal('structure', $amp10 < 8 && $vma5 < $vma20, '整理末端', 8);
        if ($rank20 < 30 && $close > $ma20 && $yClose <= $prevMa20) {
            $addSignal('structure', true, '低位階轉強', 8);
        } else if ($rank20 < 30 && $ma20 >= $prevMa20) {
            $addSignal('structure', true, '低位階止跌', 6);
        } else if ($rank20 < 30) {
            $addSignal('structure', true, '低位階', 4);
        }
        $addSignal('structure', $close > $ma20 && $volRatio < 0.8 && $low >= $yLow, '量縮抗跌', 10);
        // =========================
        // Market State
        // 不加分，只做分類
        // =========================
        $marketStates = [];
        if ($close > $ma5 && $ma5 > $ma10 && $volRatio > 1.8 && $con5 > 8) {
            $marketStates[] = '主升段';
        }
        if ($amp10 < 12 && $vma5 < $vma20 && $close > $ma20 && $con5 > 5) {
            $marketStates[] = '發動前夕';
        }
        // =========================
        // Risk 同類只觸發最嚴重
        // =========================
        // ---- 過熱類 ----
        if ($rank10 > 90 && $bia20 > 15) {
            $addSignal('risk', true, '極度過熱', -35);
        } elseif ($rank10 > 85 && $bia20 > 12) {
            $addSignal('risk', true, '短線過熱', -18);
        } elseif ($bia20 > 18) {
            $addSignal('risk', true, '乖離過大', -12);
        }
        // ---- 出貨類 ----
        if ($volRatio > 2.5 && ($close / max($yClose, 0.01)) < 1.01) {
            $addSignal('risk', true, '爆量滯漲', -30);
        } elseif ($volRatio > 2 && (($high - max($close, $open)) / max(($high - $low), 0.01)) > 0.45) {
            $addSignal('risk', true, '高檔出貨', -25);
        } elseif ($high > $yHigh && $close < $yHigh) {
            $addSignal('risk', true, '假突破', -20);
        }
        // ---- 趨勢轉弱類 ----
        if ($close < $ma20 && $s['trade_volume'] < $vma20) {
            $addSignal('risk', true, '量縮走弱', -20);
        } elseif ($ma20 < $prevMa20) {
            $addSignal('risk', true, '月線轉弱', -18);
        } elseif ($close < $ma20) {
            $addSignal('risk', true, '跌破月線', -12);
        }
        // ---- 籌碼轉弱 ----
        $addSignal('risk', $s['foreign_buy_sell'] < 0 && $s['trust_buy_sell'] < 0, '法人同步轉賣', -18);
        $addSignal('risk', $s['foreign_sum5'] < 0 && $s['trust_sum5'] < 0, '法人倒貨', -22);
        // =========================
        // Category Scores
        // =========================
        $trendScore = min(30, array_sum($signals['trend']));
        $momentumScore = min(25, array_sum($signals['momentum']));
        $chipScore = min(30, array_sum($signals['chip']));
        $structureScore = min(20, array_sum($signals['structure']));
        $riskScore = array_sum($signals['risk']);
        // =========================
        // Risk Multiplier
        // =========================
        $riskMultiplier = 1.0;
        if ($riskScore <= -20) $riskMultiplier = 0.9;
        if ($riskScore <= -40) $riskMultiplier = 0.8;
        if ($riskScore <= -60) $riskMultiplier = 0.7;
        // =========================
        // Final Score
        // =========================
        $rawScore = ($trendScore * 1.0) + ($momentumScore * 1.1) + ($chipScore * 1.1) + ($structureScore * 0.7);
        $finalScore = ($rawScore * $riskMultiplier);
        // Normalize
        $finalScore = max(0, min(100, round($finalScore)));
        // =========================
        // Rating
        // =========================
        $rating = match (true) {
            $finalScore >= 80 => 'S',
            $finalScore >= 65 => 'A',
            $finalScore >= 50 => 'B',
            $finalScore >= 35 => 'C',
            default => 'D'
        };
        // =========================
        // Strategy Type
        // 原有策略分類
        // =========================
        $strategyType = $marketStates[0] ?? '觀察';
        if (
            $trendScore >= 20 &&
            $momentumScore >= 16 &&
            $chipScore >= 20
        ) {
            $strategyType = '主升段';
        } elseif (
            $chipScore >= 22 &&
            $momentumScore < 12
        ) {
            $strategyType = '籌碼潛伏';
        } elseif (
            $momentumScore >= 18 &&
            $trendScore < 15
        ) {
            $strategyType = '短線轉強';
        } elseif (
            $riskScore <= -25
        ) {
            $strategyType = '高風險';
        }
        // =========================
        // 均線操作策略
        // 目的：
        // 不取代原本 strategy_type 而是額外描述「目前適合怎麼看這檔股票」
        //
        // 判斷核心：
        // 1. 多頭排列
        // 2. 均線上彎
        // 3. BIAS10
        // 4. BIAS10 的變化方向
        //
        // BIAS10：
        //   > +8%  → 強勢加速 / 高度偏離
        //   > +5%  → 均線偏離
        //   -2%~+5% → 沿均線
        //   < -2%  → 回踩觀察
        //   < -4%  → 回踩接回候選
        //
        // 注意：
        // 這裡目前只是「策略分類」，不是直接買賣訊號。
        // =========================
        $maBullishAlignment = $close > $ma5 && $ma5 > $ma10 && $ma10 > $ma20;
        $maRising = $ma5 > $prevMa5 && $ma10 > $prevMa10 && $ma20 > $prevMa20;
        $bia10Rising = $bia10 > $prevBia10;
        $maStrategy = classifyMaStrategy($close, $ma5, $ma10, $ma20, $prevMa5, $prevMa10, $prevMa20, $bia10, $prevBia10);
        // =========================
        // Confidence
        // =========================
        $positiveGroups = 0;
        if ($trendScore >= 15) $positiveGroups++;
        if ($momentumScore >= 12.5) $positiveGroups++;
        if ($chipScore >= 15) $positiveGroups++;
        $confidence = round(max(0, min(1, ($positiveGroups / 3) * $riskMultiplier)), 2);
        // =========================
        // Flatten Tags
        // =========================
        $tags = [];
        foreach ($signals as $group => $groupSignals) {
            foreach ($groupSignals as $tag => $score) {
                $tags[] = $tag;
            }
        }
        // =========================
        // 組合技
        // 唯一規則來源：COMBO_RULES
        // =========================
        $comboRules = [
            [
                'name' => '主升段啟動',
                'type' => 'any_all',
                'any' => [
                    ['多頭排列', '爆量突破', '外資連買'],
                    ['多頭排列', '爆量突破', '投信連買'],
                    ['多頭排列', '爆量突破', '土洋合力']
                ]
            ],
            [
                'name' => '妖股起漲型',
                'type' => 'any_all',
                'any' => [
                    ['低位階', '爆量突破', '價量齊揚'],
                    ['低位階止跌', '爆量突破', '價量齊揚'],
                    ['低位階轉強', '爆量突破', '價量齊揚']
                ]
            ],
            [
                'name' => '法人鎖碼',
                'type' => 'all',
                'tags' => ['土洋合力', '法人集中']
            ],
            [
                'name' => '量縮蓄勢', // 原名「發動前夕」，與 strategy_type 的「發動前夕」撞名，詳見問題3
                'type' => 'all',
                'tags' => ['整理末端', '量縮抗跌', '法人集中']
            ],
            [
                'name' => '波段轉強',
                'type' => 'all',
                'tags' => ['首次站上月線', '均線上彎', '量縮抗跌']
            ],
            [
                // 原名「洗盤完成」，2026-11-22 更名：comboTracking 回測顯示此組合在 5d
                // 平均為淨負值，原名暗示「洗盤已結束、即將轉強」的確定語氣與實際
                // 表現不符，容易造成誤判，改用語氣較中性保留觀察空間的名稱。
                'name' => '假止跌',
                'type' => 'any_all',
                'any' => [
                    ['融資減肥', '外資連買'],
                    ['融資減肥', '投信連買'],
                    ['融資減肥', '土洋合力']
                ]
            ],
            [
                'name' => '出貨警訊',
                'type' => 'any',
                'tags' => ['爆量滯漲', '高檔出貨', '假突破']
            ],
            [
                'name' => '主升段末端',
                'type' => 'any',
                'tags' => ['極度過熱', '乖離過大']
            ],
            [
                'name' => '趨勢反轉',
                'type' => 'all',
                'tags' => ['跌破月線', '法人倒貨']
            ]
        ];
        $hasAllTags = function (array $requiredTags, array $currentTags): bool {
            foreach ($requiredTags as $tag) {
                if (!in_array($tag, $currentTags, true)) return false;
            }
            return true;
        };
        $matchedCombos = [];
        foreach ($comboRules as $rule) {
            $matched = false;
            switch ($rule['type']) {
                case 'all':
                    $matched = $hasAllTags($rule['tags'], $tags);
                    break;
                case 'any':
                    foreach ($rule['tags'] as $tag) {
                        if (in_array($tag, $tags, true)) {
                            $matched = true;
                            break;
                        }
                    }
                    break;
                case 'any_all':
                    foreach ($rule['any'] as $requiredTags) {
                        if ($hasAllTags($requiredTags, $tags)) {
                            $matched = true;
                            break;
                        }
                    }
                    break;
            }
            if ($matched) $matchedCombos[] = $rule['name'];
        }
        // hint 保留給舊版前端 / 舊資料使用。
        // 實際內容直接來自唯一的 COMBO_RULES。
        // =========================
        // Trigger Reasons
        // =========================
        $triggerReasons = [];
        if ($s['foreign_streak_days'] >= 3) $triggerReasons[] = '外資連買 ' . $s['foreign_streak_days'] . ' 日';
        if ($volRatio > 1.5) $triggerReasons[] = '成交量放大 ' . round($volRatio, 2) . ' 倍';
        if ($close > $yHigh) $triggerReasons[] = '突破前高';
        if ($con20 > 10) $triggerReasons[] = '法人持股集中度提升';
        // =========================
        // 產業概念
        // =========================
        $industry = $profile[$s['stock_id']]['industry'] ?? '';
        $subIndustry = $profile[$s['stock_id']]['sub_industry'] ?? [];
        $concept = $profile[$s['stock_id']]['concept'] ?? [];
        // =========================
        // 輸出
        // =========================
        $dashboardResults[] = [
            'stock_id' => $s['stock_id'],
            'stock_name' => $stocksMap[$s['stock_id']]['stock_name'] ?? '',
            'stock_type' => $stocksMap[$s['stock_id']]['stock_type'] ?? '',
            'industry' => $industry,
            'subIndustry' => $subIndustry,
            'concept' => $concept,
            'score' => $finalScore,
            'rating' => $rating,
            'strategy_type' => $strategyType,
            'ma_strategy' => $maStrategy,
            'confidence' => $confidence,
            'trend_score' => round($trendScore),
            'momentum_score' => round($momentumScore),
            'chip_score' => round($chipScore),
            'structure_score' => round($structureScore),
            'risk_score' => round($riskScore),
            'shareholder_analysis' => $shareholderAnalysis, // 股東籌碼週資料分析
            'close' => round($close, 2),
            'yesterday_high' => round($yHigh, 2),
            'yesterday_low' => round($yLow, 2),
            'vol' => round($s['trade_volume'] / 1000, 0),
            'vol_ratio' => round($volRatio, 2),
            'rank10' => round($rank10, 2),
            'rank20' => round($rank20, 2),
            'amp10' => round($amp10, 2),
            'amp20' => round($amp20, 2),
            'ma5' => round($ma5, 2),
            'ma10' => round($ma10, 2),
            'ma20' => round($ma20, 2),
            'ma60' => round($ma60, 2),
            'vma5' => round($vma5 / 1000, 0),
            'vma10' => round($vma10 / 1000, 0),
            'vma20' => round($vma20 / 1000, 0),
            'bia5' => round($bia5, 2),
            'bia10' => round($bia10, 2),
            'bia20' => round($bia20, 2),
            'con1' => round($con1, 2),
            'con5' => round($con5, 2),
            'con10' => round($con10, 2),
            'con20' => round($con20, 2),
            'foreign_buy_sell' => $s['foreign_buy_sell'],
            'trust_buy_sell' => $s['trust_buy_sell'],
            'foreign_sum5' => round($s['foreign_sum5'] / 1000, 0),
            'foreign_sum10' => round($s['foreign_sum10'] / 1000, 0),
            'foreign_sum20' => round($s['foreign_sum20'] / 1000, 0),
            'trust_sum5' => round($s['trust_sum5'] / 1000, 0),
            'trust_sum10' => round($s['trust_sum10'] / 1000, 0),
            'trust_sum20' => round($s['trust_sum20'] / 1000, 0),
            'foreign_streak_days' => (int)$s['foreign_streak_days'],
            'trust_streak_days' => (int)$s['trust_streak_days'],
            'margin_balance' => (int)$s['margin_balance'],
            'margin_balance_diff' => (int)$s['margin_balance_diff'],
            'margin_balance_diff_sum5' => (int)$s['margin_balance_diff_sum5'],
            'squeeze' => round($squeeze, 2),
            'bullet' => round($bullet, 2),
            'net_sbl' => round($s['net_sbl'] / 1000, 0),
            'net_sbl_sum5' => round($s['net_sbl_sum5'] / 1000, 0),
            'sbl_total' => round($s['sbl_total'] / 1000, 0),
            'sbl_sold_balance' => round($s['sbl_sold_balance'] / 1000, 0),
            'signals' => $signals,
            'tags' => $tags,
            'trigger_reasons' => $triggerReasons,
            'matched_combos' => $matchedCombos
        ];
    }
    // =========================
    // Sort by Score
    // =========================
    usort($dashboardResults, fn($a, $b) => $b['score'] <=> $a['score']);
    return $dashboardResults;
}

function getStockAnalysisChart(PDO $pdo, string $stockId, string $targetDate, int $displayDays = 20): array
{
    $stocksMap = getStocksMap();
    if (!isset($stocksMap[$stockId])) {
        return [
            'stockId' => $stockId,
            'series' => [],
            'shareholder' => null
        ];
    }
    // =========================================================
    // 1. 取得日線資料
    // 額外抓資料供 5 / 20 日均量與累計計算使用
    // =========================================================
    $fetchLimit = $displayDays + 20;
    if ($stocksMap[$stockId]['stock_type'] === 'TPEx' || $stocksMap[$stockId]['stock_type'] === 'ESM') {
        $sql = "
            SELECT 
                h.trade_date,
                h.close_price,
                h.trade_volume,
                i.total_buy_sell AS inst_diff,
                m.margin_balance,
                s.sbl_sold,
                s.sbl_return
            FROM TPEx_stock_history h
            LEFT JOIN TPEx_stock_insti i
                ON h.trade_date = i.trade_date
                AND h.stock_id = i.stock_id
            LEFT JOIN TPEx_stock_margin m
                ON h.trade_date = m.trade_date
                AND h.stock_id = m.stock_id
            LEFT JOIN TPEx_stock_sbl_sold s
                ON h.trade_date = s.trade_date
                AND h.stock_id = s.stock_id
            WHERE h.stock_id = :stockId
                AND h.trade_date <= :targetDate
            ORDER BY h.trade_date DESC
            LIMIT :limit
        ";
    } elseif ($stocksMap[$stockId]['stock_type'] === 'TSE') {
        $sql = "
            SELECT 
                h.trade_date,
                h.close_price,
                h.trade_volume,
                i.total_buy_sell AS inst_diff,
                m.margin_balance,
                s.sbl_sold,
                s.sbl_return
            FROM stock_history h
            LEFT JOIN stock_insti i
                ON h.trade_date = i.trade_date
                AND h.stock_id = i.stock_id
            LEFT JOIN stock_margin m
                ON h.trade_date = m.trade_date
                AND h.stock_id = m.stock_id
            LEFT JOIN stock_sbl_sold s
                ON h.trade_date = s.trade_date
                AND h.stock_id = s.stock_id
            WHERE h.stock_id = :stockId
                AND h.trade_date <= :targetDate
            ORDER BY h.trade_date DESC
            LIMIT :limit
        ";
    } else {
        return [
            'stockId' => $stockId,
            'series' => [],
            'shareholder' => null
        ];
    }
    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':stockId', $stockId);
    $stmt->bindValue(':targetDate', $targetDate);
    $stmt->bindValue(':limit', $fetchLimit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
    $count = count($rows);
    // =========================================================
    // 2. 取得最近股東資料 取 targetDate 以前最近 8 筆週資料
    // =========================================================
    $shareholderSql = "
        SELECT trade_date, shareholder_count, total_shares
        FROM stock_shareholder
        WHERE stock_id = :stockId AND trade_date <= :targetDate
        ORDER BY trade_date DESC LIMIT 8
    ";
    $shareholderStmt = $pdo->prepare($shareholderSql);
    $shareholderStmt->execute([
        ':stockId' => $stockId,
        ':targetDate' => $targetDate
    ]);
    $shareholderRows = array_reverse($shareholderStmt->fetchAll(PDO::FETCH_ASSOC));
    // =========================================================
    // 3. 整理股東歷史資料
    // =========================================================
    $shareholderHistory = [];
    foreach ($shareholderRows as $index => $row) {
        $shareholderCount = (int)$row['shareholder_count'];
        $totalShares = (int)$row['total_shares'];
        $averageLots = $shareholderCount > 0 ? round(($totalShares / $shareholderCount) / 1000, 2) : null;
        $previous = $shareholderRows[$index - 1] ?? null;
        $change = null;
        $changePercent = null;
        if ($previous) {
            $previousCount = (int)$previous['shareholder_count'];
            $change = $shareholderCount - $previousCount;
            if ($previousCount > 0) $changePercent = round(($change / $previousCount) * 100, 2);
        }
        $shareholderHistory[] = [
            'date' => date('m/d', strtotime($row['trade_date'])),
            'trade_date' => $row['trade_date'],
            'shareholder_count' => $shareholderCount,
            'total_shares' => $totalShares,
            'average_lots' => $averageLots,
            'change' => $change,
            'change_percent' => $changePercent
        ];
    }
    // =========================================================
    // 4. 股東籌碼分析
    // =========================================================
    $shareholderAnalysis = [
        'trend' => 'neutral',
        'label' => '資料不足',
        'score' => 0,
        'latest_change' => null,
        'latest_change_percent' => null,
        'period_change' => null,
        'period_change_percent' => null,
        'average_lots_change_percent' => null,
        'consecutive_up' => 0,
        'consecutive_down' => 0,
        'down_streak_level' => 'none',
        'data_count' => count($shareholderHistory),
        'analysis_period_weeks' => 8
    ];
    $shareholderCount = count($shareholderHistory);
    if ($shareholderCount >= 2) {
        $latest = $shareholderHistory[$shareholderCount - 1];
        $previous = $shareholderHistory[$shareholderCount - 2];
        // -----------------------------------------------------
        // 最新週變化
        // -----------------------------------------------------
        $shareholderAnalysis['latest_change'] = $latest['shareholder_count'] - $previous['shareholder_count'];
        $shareholderAnalysis['latest_change_percent'] = $previous['shareholder_count'] > 0 ? round(($shareholderAnalysis['latest_change'] / $previous['shareholder_count']) * 100, 2) : null;
        // -----------------------------------------------------
        // 期間累積變化
        // -----------------------------------------------------
        $first = $shareholderHistory[0];
        $shareholderAnalysis['period_change'] = $latest['shareholder_count'] - $first['shareholder_count'];
        if ($first['shareholder_count'] > 0) $shareholderAnalysis['period_change_percent'] = round(($shareholderAnalysis['period_change'] / $first['shareholder_count']) * 100, 2);
        // -----------------------------------------------------
        // 平均持股變化
        // -----------------------------------------------------
        if ($first['average_lots'] !== null && $first['average_lots'] > 0 && $latest['average_lots'] !== null) {
            $shareholderAnalysis['average_lots_change_percent'] = round((($latest['average_lots'] - $first['average_lots']) / $first['average_lots']) * 100, 2);
        }
        // -----------------------------------------------------
        // 連續增加 / 減少週數
        // -----------------------------------------------------
        $consecutiveUp = 0;
        $consecutiveDown = 0;
        for ($i = $shareholderCount - 1; $i > 0; $i--) {
            $currentCount = $shareholderHistory[$i]['shareholder_count'];
            $previousCount = $shareholderHistory[$i - 1]['shareholder_count'];
            if ($currentCount > $previousCount) {
                if ($consecutiveDown > 0) break;
                $consecutiveUp++;
            } elseif ($currentCount < $previousCount) {
                if ($consecutiveUp > 0) break;
                $consecutiveDown++;
            } else {
                break;
            }
        }
        $shareholderAnalysis['consecutive_up'] = $consecutiveUp;
        $shareholderAnalysis['consecutive_down'] = $consecutiveDown;
        // -----------------------------------------------------
        // 連續減少分級（與 getBatchShareholderAnalysis() 門檻一致）
        // -----------------------------------------------------
        if ($consecutiveDown >= 6) {
            $shareholderAnalysis['down_streak_level'] = 'long';
        } elseif ($consecutiveDown >= 4) {
            $shareholderAnalysis['down_streak_level'] = 'medium';
        } elseif ($consecutiveDown >= 2) {
            $shareholderAnalysis['down_streak_level'] = 'short';
        }
        // =====================================================
        // 5. 股東籌碼初步評分
        // 暫時獨立評分，不併入個股總評分
        // =====================================================
        $score = 0;
        // 最新週股東減少
        if ($shareholderAnalysis['latest_change_percent'] !== null) {
            if ($shareholderAnalysis['latest_change_percent'] <= -1) {
                $score += 1;
            } elseif ($shareholderAnalysis['latest_change_percent'] >= 1) {
                $score -= 1;
            }
        }
        // 最近期間累積變化
        if ($shareholderAnalysis['period_change_percent'] !== null) {
            if ($shareholderAnalysis['period_change_percent'] <= -3) {
                $score += 2;
            } elseif ($shareholderAnalysis['period_change_percent'] >= 3) {
                $score -= 2;
            }
        }
        // 連續性
        if ($consecutiveDown >= 2) $score += 2;
        if ($consecutiveUp >= 2) $score -= 2;
        // 平均持股變化
        if ($shareholderAnalysis['average_lots_change_percent'] !== null) {
            if (
                $shareholderAnalysis['average_lots_change_percent'] >= 3
            ) {
                $score += 1;
            } elseif (
                $shareholderAnalysis['average_lots_change_percent'] <= -3
            ) {
                $score -= 1;
            }
        }
        $score = max(-6, min(6, $score));
        $shareholderAnalysis['score'] = $score;
        // =====================================================
        // 6. 籌碼狀態
        // =====================================================
        if ($score >= 4) {
            $shareholderAnalysis['trend'] = 'bullish';
            $shareholderAnalysis['label'] = '籌碼明顯集中';
        } elseif ($score >= 2) {
            $shareholderAnalysis['trend'] = 'slightly_bullish';
            $shareholderAnalysis['label'] = '籌碼偏集中';
        } elseif ($score <= -4) {
            $shareholderAnalysis['trend'] = 'bearish';
            $shareholderAnalysis['label'] = '籌碼明顯分散';
        } elseif ($score <= -2) {
            $shareholderAnalysis['trend'] = 'slightly_bearish';
            $shareholderAnalysis['label'] = '籌碼偏分散';
        } else {
            $shareholderAnalysis['trend'] = 'neutral';
            $shareholderAnalysis['label'] = '籌碼中性';
        }
    }
    // =========================================================
    // 7. 建立 20 日趨勢資料
    // =========================================================
    $results = [];
    for ($i = 0; $i < $count; $i++) {
        if ($i < ($count - $displayDays)) continue;
        $curr = $rows[$i];
        $prev = $rows[$i - 1] ?? $curr;
        // -----------------------------------------------------
        // 法人
        // -----------------------------------------------------
        $instDiff = round(($curr['inst_diff'] ?? 0) / 1000);
        $instCum5 = 0;
        for ($j = max(0, $i - 4); $j <= $i; $j++) {
            $instCum5 += ($rows[$j]['inst_diff'] ?? 0);
        }
        $instCum5 = round($instCum5 / 1000);
        // -----------------------------------------------------
        // 融資
        // -----------------------------------------------------
        $marginToday = $curr['margin_balance'] ?? 0;
        $marginPrev = $prev['margin_balance'] ?? $marginToday;
        $marginDiff = round($marginToday - $marginPrev);
        $refMargin5 = $rows[max(0, $i - 5)]['margin_balance'] ?? $marginToday;
        $marginCum5 = round($marginToday - $refMargin5);
        // -----------------------------------------------------
        // 借券
        // -----------------------------------------------------
        $sblNetDiff = ($curr['sbl_sold'] ?? 0) - ($curr['sbl_return'] ?? 0);
        $sblNetDiffIdx = round($sblNetDiff / 1000);
        $sblNet5 = 0;
        for ($k = max(0, $i - 4); $k <= $i; $k++) {
            $sblNet5 += (($rows[$k]['sbl_sold'] ?? 0) - ($rows[$k]['sbl_return'] ?? 0));
        }
        $sblNet5 = round($sblNet5 / 1000);
        // -----------------------------------------------------
        // 5日均量
        // -----------------------------------------------------
        $volSum5 = 0;
        $volCount5 = 0;
        for ($v = max(0, $i - 4); $v <= $i; $v++) {
            $volSum5 += ($rows[$v]['trade_volume'] ?? 0);
            $volCount5++;
        }
        $lineAverageVolume5 = $volCount5 > 0 ? round(($volSum5 / $volCount5) / 1000) : null;
        // -----------------------------------------------------
        // 20日均量
        // -----------------------------------------------------
        $volSum20 = 0;
        $volCount20 = 0;
        for ($v = max(0, $i - 19); $v <= $i; $v++) {
            $volSum20 += ($rows[$v]['trade_volume'] ?? 0);
            $volCount20++;
        }
        $lineAverageVolume20 = $volCount20 > 0 ? round(($volSum20 / $volCount20) / 1000) : null;
        // -----------------------------------------------------
        // 均價 MA5 / MA10 / MA20
        // -----------------------------------------------------
        $priceSum5 = 0;
        $priceCount5 = 0;
        for ($p = max(0, $i - 4); $p <= $i; $p++) {
            $priceSum5 += (float)($rows[$p]['close_price'] ?? 0);
            $priceCount5++;
        }
        $ma5 = $priceCount5 > 0 ? round($priceSum5 / $priceCount5, 2) : null;

        $priceSum10 = 0;
        $priceCount10 = 0;
        for ($p = max(0, $i - 9); $p <= $i; $p++) {
            $priceSum10 += (float)($rows[$p]['close_price'] ?? 0);
            $priceCount10++;
        }
        $ma10 = $priceCount10 > 0 ? round($priceSum10 / $priceCount10, 2) : null;

        $priceSum20 = 0;
        $priceCount20 = 0;
        for ($p = max(0, $i - 19); $p <= $i; $p++) {
            $priceSum20 += (float)($rows[$p]['close_price'] ?? 0);
            $priceCount20++;
        }
        $ma20 = $priceCount20 > 0 ? round($priceSum20 / $priceCount20, 2) : null;
        // -----------------------------------------------------
        // 組合資料
        // -----------------------------------------------------
        $results[] = [
            'date' => date('m/d', strtotime($curr['trade_date'])),
            'price' => (float)$curr['close_price'],
            'close' => (float)$curr['close_price'],
            'volume' => round(($curr['trade_volume'] ?? 0) / 1000),
            // 柱狀
            'bar_inst' => $instDiff,
            'bar_margin' => $marginDiff,
            'bar_sbl' => $sblNetDiffIdx,
            // 5日累積
            'line_inst5' => $instCum5,
            'line_margin5' => $marginCum5,
            'line_sbl5' => $sblNet5,
            // 均量
            'line_average_volume5' => $lineAverageVolume5,
            'line_average_volume20' => $lineAverageVolume20,
            // 均價（供前端畫 MA5/10/20 線段，判斷股價是否偏離均線）
            'ma5' => $ma5,
            'ma10' => $ma10,
            'ma20' => $ma20
        ];
    }
    // =========================================================
    // 8. 回傳
    // =========================================================
    return [
        'stockId' => $stockId,
        'series' => $results,
        'shareholder' => [
            'latest' => !empty($shareholderHistory) ? end($shareholderHistory) : null,
            'history' => $shareholderHistory,
            'analysis' => $shareholderAnalysis
        ]
    ];
}

// 大盤
function getTAIEX(PDO $pdo, string $targetDate): ?float
{
    $taiex = null;
    for ($i = 1; $i <= 10; $i++) {
        if (empty($taiex)) {
            $taiex = getDataWithFinmind($pdo, [
                'dataset' => "TaiwanVariousIndicators5Seconds",
                'start_date' => $targetDate,
            ]);
            if (!empty($taiex) && str_starts_with(end($taiex['data'])['date'], $targetDate)) {
                $taiex = (float)end($taiex['data'])['TAIEX'];
            } else {
                $url = "https://openapi.twse.com.tw/v1/exchangeReport/FMTQIK";
                $response = fetchUrl($url);
                if (isset($response['stat']) && $response['stat'] === 'error') {
                    $taiex = null;
                } else {
                    $taiex = (float)end($response)['TAIEX'];
                }
            }
        }
        if (!empty($taiex)) {
            break;
        } else {
            if ($i <= 9) {
                writeLog($pdo, 'getTAIEX', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 60秒後重試", 'warning');
                sleep(60);
            } else {
                writeLog($pdo, 'getTAIEX', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 停止重試, 退出更新基本資料", 'error');
                throw new RuntimeException("加權指數 取得失敗 退出");
            }
        }
    }
    return $taiex;
}

function getOpenInterest(PDO $pdo, string $targetDate): ?array
{
    $return = [];
    $openInterestTX = null;
    $openInterestMTX = null;
    $openInterestTMF = null;
    $OI = null;
    for ($i = 1; $i <= 10; $i++) {
        if (empty($openInterestTX) || !isset($openInterestTX['data'])) {
            $openInterestTX = getDataWithFinmind($pdo, [
                'dataset' => "TaiwanFuturesInstitutionalInvestors",
                'data_id' => 'TX',
                'start_date' => $targetDate,
                'end_date' => $targetDate
            ]);
        }
        if (empty($openInterestMTX) || !isset($openInterestMTX['data'])) {
            $openInterestMTX = getDataWithFinmind($pdo, [
                'dataset' => "TaiwanFuturesInstitutionalInvestors",
                'data_id' => 'MTX',
                'start_date' => $targetDate,
                'end_date' => $targetDate
            ]);
        }
        if (empty($openInterestTMF) || !isset($openInterestTMF['data'])) {
            $openInterestTMF = getDataWithFinmind($pdo, [
                'dataset' => "TaiwanFuturesInstitutionalInvestors",
                'data_id' => 'TMF',
                'start_date' => $targetDate,
                'end_date' => $targetDate
            ]);
        }
        if (empty($OI) || !isset($OI['data'])) {
            $OI = getDataWithFinmind($pdo, [
                'dataset' => "TaiwanFuturesDaily",
                'data_id' => 'MTX',
                'start_date' => $targetDate,
                'end_date' => $targetDate
            ]);
        }
        if (
            isset($openInterestTX['data']) && !empty($openInterestTX['data']) &&
            isset($openInterestMTX['data']) && !empty($openInterestMTX['data']) &&
            isset($openInterestTMF['data']) && !empty($openInterestTMF['data']) &&
            isset($OI['data']) && !empty($OI['data'])
        ) {
            break;
        } else {
            if ($i <= 9) {
                writeLog($pdo, 'getOpenInterest', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 60秒後重試", 'warning');
                sleep(60);
            } else {
                writeLog($pdo, 'getOpenInterest', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 停止重試, 退出更新 外資台指期未平倉", 'error');
                throw new RuntimeException("外資台指期未平倉 取得失敗 退出");
            }
        }
    }

    // 小台指散戶多空比
    $totalOI = 0;
    $totalNetLongInsti = 0;
    $totalNetShortInsti = 0;
    foreach ($OI['data'] as $v) {
        $totalOI += $v['open_interest'];
    }
    foreach ($openInterestMTX['data'] as $item) {
        $totalNetLongInsti += $item['long_open_interest_balance_volume'];
        $totalNetShortInsti += $item['short_open_interest_balance_volume'];
    }
    $return['mxf_retail_ratio'] = ($totalNetShortInsti - $totalNetLongInsti) * 100 / $totalOI;

    foreach ([...$openInterestTX['data'], ...$openInterestMTX['data'], ...$openInterestTMF['data']] as $item) {
        if (in_array($item['futures_id'], ['TX', 'MTX', 'TMF']) && $item['institutional_investors'] == "外資") {
            switch ($item['futures_id']) {
                case 'TX':
                    $return['txf_foreign_long'] = $item['long_open_interest_balance_volume'];
                    $return['txf_foreign_short'] = $item['short_open_interest_balance_volume'];
                    $return['txf_foreign_net'] = $item['long_open_interest_balance_volume'] - $item['short_open_interest_balance_volume'];
                    break;
                case 'MTX':
                    $return['mxf_foreign_long'] = $item['long_open_interest_balance_volume'];
                    $return['mxf_foreign_short'] = $item['short_open_interest_balance_volume'];
                    $return['mxf_foreign_net'] = $item['long_open_interest_balance_volume'] - $item['short_open_interest_balance_volume'];
                    break;
                case 'TMF':
                    $return['tmf_foreign_long'] = $item['long_open_interest_balance_volume'];
                    $return['tmf_foreign_short'] = $item['short_open_interest_balance_volume'];
                    $return['tmf_foreign_net'] = $item['long_open_interest_balance_volume'] - $item['short_open_interest_balance_volume'];
                    break;
            }
        }
    }
    return $return;
}

function getPutCallRatio(string $targetDate): ?float
{
    $jsonFile = "pc_ratio.json";
    if (file_exists($jsonFile)) {
        $pc = json_decode(file_get_contents($jsonFile), true);
        if (!is_array($pc)) throw new RuntimeException("{$jsonFile} 資料格式錯誤");
        foreach ($pc as $item) {
            if (strtotime($item['date']) === strtotime($targetDate)) return (float)$item['oi_pcr'];
        }
        throw new RuntimeException("{$jsonFile} 中未有符合日期資料 退出");
    }
    throw new RuntimeException("{$jsonFile} 檔案不存在 退出");
}

function getInstiBuySell(PDO $pdo, string $targetDate): ?array
{
    $institutional = [];
    $return = [];
    for ($i = 1; $i <= 10; $i++) {
        $institutionalBuySell = getDataWithFinmind($pdo, [
            'dataset' => "TaiwanStockTotalInstitutionalInvestors",
            'start_date' => $targetDate,
            'end_date' => $targetDate,
        ]);
        if ($institutionalBuySell['msg'] === "success" && $institutionalBuySell['status'] === 200 && !empty($institutionalBuySell['data'])) {
            foreach ($institutionalBuySell['data'] as $item) {
                $institutional[$item['name']] = [
                    'buy' => round($item['buy'] / 1e8, 1),
                    'sell' => round($item['sell'] / 1e8, 1),
                    'total' => round(($item['buy'] - $item['sell']) / 1e8, 1)
                ];
            }
            $return = [
                "insti_total_buy" => $institutional['total']['buy'],
                "insti_total_sell" => $institutional['total']['sell'],
                "insti_foreign_buy" => $institutional['Foreign_Investor']['buy'],
                "insti_foreign_sell" => $institutional['Foreign_Investor']['sell'],
                "insti_trust_buy" => $institutional['Investment_Trust']['buy'],
                "insti_trust_sell" => $institutional['Investment_Trust']['sell'],
                "insti_dealer_buy" => $institutional['Dealer_self']['buy'],
                "insti_dealer_sell" => $institutional['Dealer_self']['sell'],
                "insti_dealer_risk_buy" => $institutional['Dealer_Hedging']['buy'],
                "insti_dealer_risk_sell" => $institutional['Dealer_Hedging']['sell']
            ];
        }
        if (!empty($return)) {
            break;
        } else {
            if ($i <= 9) {
                writeLog($pdo, 'getInstiBuySell', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 60秒後重試", 'warning');
                sleep(60);
            } else {
                writeLog($pdo, 'getInstiBuySell', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 停止重試, 退出更新三大法人買賣超", 'error');
                throw new RuntimeException("三大法人買賣超 取得失敗 退出");
            }
        }
    }
    return $return;
}

/**
 * 計算指定數值在歷史序列中的百分位排名（0~100）。
 *
 * 2026-11-22 新增原因：
 * 選擇權 P/C OI Ratio 原本用寫死的絕對門檻（如 <=80）判斷市場情緒，
 * 但其原生水位會受選擇權市場結構性供給面因素影響而長期緩慢位移
 * （例如：主動式掩護性買權 ETF 規模成長，持續賣出買權使買權未平倉量
 * 墊高），與當下真正的多空情緒脫鉤；一旦結構性位移發生，絕對門檻可能
 * 連續數十個交易日天天觸發同一側訊號，失去「異常/極端」的辨識力。
 * 改成在近期自身分布中的百分位排名後，門檻會自動跟著結構性基期位移
 * 重新校準，只標記真正相對罕見的高低檔。
 *
 * @param array $values 歷史數值序列（含或不含 null 皆可，函式內會自動過濾 null）
 * @param float $target 要計算百分位的目標值
 * @param int $minSample 樣本數下限，低於此門檻視為資料不足，回傳 null
 * @return float|null 0~100 的百分位排名（50 代表中位數）；樣本不足時回傳 null
 */
function calculatePercentileRank(array $values, float $target, int $minSample = 20): ?float
{
    $values = array_values(array_filter($values, fn($v) => $v !== null));
    $n = count($values);
    if ($n < $minSample) return null;
    sort($values);
    $below = 0;
    $equal = 0;
    foreach ($values as $v) {
        if ($v < $target) {
            $below++;
        } elseif ($v == $target) {
            $equal++;
        }
    }
    return round((($below + $equal / 2) / $n) * 100, 1);
}

function analyzeMarketTrend(PDO $pdo): void
{
    // =========================================================
    // 1. 60日大盤資料
    // =========================================================
    // 2026-12-03 修正：原本只抓60筆，但60日漲跌幅需要「60個交易日前」那一筆
    // 當比較基準，也就是第61筆，$rows[60]永遠不存在、isset()恆為false，
    // 60日變化率因此永遠算不出來（跟DB實際有多少天資料無關）。
    // 改成多抓1筆（61筆）到 $rowsForLookback 專門提供這個比較基準，
    // $rows 維持只取最新60筆，確保其他「近60日」的歷史圖表、P/C OI Ratio
    // 百分位排名等邏輯完全不受影響。
    $sql = "SELECT * FROM market_daily ORDER BY trade_date DESC LIMIT 61";
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    $rowsForLookback = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($rowsForLookback)) throw new RuntimeException('查詢不到大盤歷史資料');
    $rows = array_slice($rowsForLookback, 0, 60);
    $latest = $rows[0];
    $targetDate = $latest['trade_date'];

    // =========================================================
    // 2. 加權指數
    // =========================================================
    $close = (float)$latest['twii_close'];
    $changePercent = null;
    $change5d = null;
    $change20d = null;
    $change60d = null;
    if (isset($rows[1])) {
        $prevClose = (float)$rows[1]['twii_close'];
        if ($prevClose != 0) $changePercent = (($close - $prevClose) / $prevClose) * 100;
    }
    foreach ([5, 20, 60] as $days) {
        if (!isset($rowsForLookback[$days])) continue;
        $base = (float)$rowsForLookback[$days]['twii_close'];
        if ($base == 0) continue;
        ${"change{$days}d"} = (($close - $base) / $base) * 100;
    }
    $indexHistory = [];
    foreach (array_reverse($rows) as $row) {
        $indexHistory[] = [
            'date' => date('m/d', strtotime($row['trade_date'])),
            'value' => (float)$row['twii_close']
        ];
    }
    // =========================================================
    // 3. 外資期貨未平倉
    // =========================================================
    $futures = [];
    foreach (['txf' => 'txf_foreign', 'mxf' => 'mxf_foreign', 'tmf' => 'tmf_foreign'] as $key => $prefix) {
        $futures[$key] = [
            'long' => (int)$latest[$prefix . '_long'],
            'short' => (int)$latest[$prefix . '_short'],
            'net' => (int)$latest[$prefix . '_net']
        ];
    }
    $futuresHistory = [];
    foreach (array_reverse($rows) as $row) {
        $futuresHistory[] = [
            'date' => date('m/d', strtotime($row['trade_date'])),
            'txf' => (int)$row['txf_foreign_net'],
            'mxf' => (int)$row['mxf_foreign_net'],
            'tmf' => (int)$row['tmf_foreign_net']
        ];
    }
    $futures['history'] = $futuresHistory;
    // =========================================================
    // 4. 市場情緒
    // =========================================================
    $retailRatio = $latest['mxf_retail_ratio'] !== null ? (float)$latest['mxf_retail_ratio'] : null;
    $putCallRatio = $latest['txo_put_call_ratio'] !== null ? (float)$latest['txo_put_call_ratio'] : null;
    // P/C OI Ratio 改用「近60日百分位排名」取代絕對門檻，理由見 calculatePercentileRank() 函式註解。
    $putCallRatioHistoryValues = array_map(
        fn($row) => $row['txo_put_call_ratio'] !== null ? (float)$row['txo_put_call_ratio'] : null,
        $rows
    );
    $putCallRatioPercentile = $putCallRatio !== null
        ? calculatePercentileRank($putCallRatioHistoryValues, $putCallRatio)
        : null;
    $sentimentHistory = [];
    foreach (array_reverse($rows) as $row) {
        $sentimentHistory[] = [
            'date' => date('m/d', strtotime($row['trade_date'])),
            'retailRatio' => $row['mxf_retail_ratio'] !== null ? (float)$row['mxf_retail_ratio'] : null,
            'putCallRatio' => $row['txo_put_call_ratio'] !== null ? (float)$row['txo_put_call_ratio'] : null
        ];
    }
    // =========================================================
    // 5. 市場情緒
    // 小台散戶多空比：反向指標
    //   正值 → 散戶偏多 → 對多方較不利
    //   負值 → 散戶偏空 → 對多方較有利
    // P/C OI Ratio：
    //   高 → 市場避險/悲觀程度較高 → 反向偏多
    //   低 → 市場樂觀程度較高 → 反向偏空
    // 目前資料不足時，先依「當日狀態」判斷。未來累積更多資料後，可進一步加入連續天數。
    // =========================================================
    $sentimentScore = 0;
    // ---------------------------------------------------------
    // 5-1. 小台散戶多空比
    // ---------------------------------------------------------
    if ($retailRatio !== null) {
        if ($retailRatio >= 30) { // 散戶明顯偏空 → 反向偏多
            $sentimentScore += 2;
        } elseif ($retailRatio >= 15) { // 散戶偏空 → 反向偏多
            $sentimentScore += 1;
        } elseif ($retailRatio <= -30) { // 散戶明顯偏多 → 反向偏空
            $sentimentScore -= 2;
        } elseif ($retailRatio <= -15) { // 散戶偏多 → 反向偏空
            $sentimentScore -= 1;
        }
    }
    // ---------------------------------------------------------
    // 5-2. 選擇權 P/C OI Ratio（改用近60日百分位排名，理由見 calculatePercentileRank() 註解）
    // ---------------------------------------------------------
    if ($putCallRatioPercentile !== null) {
        if ($putCallRatioPercentile >= 90) {
            // 位於近60日相對高檔 → Put OI 相對明顯偏高 → 市場避險/悲觀情緒偏高 → 反向偏多
            $sentimentScore += 2;
        } elseif ($putCallRatioPercentile >= 70) { // 偏保守
            $sentimentScore += 1;
        } elseif ($putCallRatioPercentile <= 10) { // 位於近60日相對低檔 → 市場樂觀程度偏高 → 反向偏空
            $sentimentScore -= 2;
        } elseif ($putCallRatioPercentile <= 30) { // 偏樂觀
            $sentimentScore -= 1;
        }
    }
    // ---------------------------------------------------------
    // 5-3. 情緒總體判斷
    // 注意：$sentimentScore 由 5-1（最高±2）+ 5-2（最高±2）組成，
    // 實際可能範圍僅 -4 ～ +4，門檻需對齊此範圍（原本誤用 ±8/±4，
    // 導致「偏多」「偏空」在數學上永遠無法觸發）。
    // ---------------------------------------------------------
    if ($sentimentScore >= 3) {
        $sentimentTrend = '🟢 偏多';
    } elseif ($sentimentScore >= 1) {
        $sentimentTrend = '🟢 稍偏多';
    } elseif ($sentimentScore <= -3) {
        $sentimentTrend = '🔴 偏空';
    } elseif ($sentimentScore <= -1) {
        $sentimentTrend = '🔴 稍偏空';
    } else {
        $sentimentTrend = '🟡 中性';
    }
    // =========================================================
    // 6. 法人買賣超
    // 直接使用 market_daily 已儲存資料
    // 單位：億元
    //
    // total20MA：三大法人買賣超 20 日均線
    // 用來觀察法人資金流向的中短期連續性
    // =========================================================
    $institutional = [
        'total' => [
            'buy'  => (float)$latest['insti_total_buy'],
            'sell' => (float)$latest['insti_total_sell'],
            'net'  => round((float)$latest['insti_total_buy'] - (float)$latest['insti_total_sell'], 1)
        ],
        'foreign' => [
            'buy'  => (float)$latest['insti_foreign_buy'],
            'sell' => (float)$latest['insti_foreign_sell'],
            'net'  => round((float)$latest['insti_foreign_buy'] - (float)$latest['insti_foreign_sell'], 1)
        ],
        'trust' => [
            'buy'  => (float)$latest['insti_trust_buy'],
            'sell' => (float)$latest['insti_trust_sell'],
            'net'  => round((float)$latest['insti_trust_buy'] - (float)$latest['insti_trust_sell'], 1)
        ],
        'dealer' => [
            'buy'  => (float)$latest['insti_dealer_buy'],
            'sell' => (float)$latest['insti_dealer_sell'],
            'net'  => round((float)$latest['insti_dealer_buy'] - (float)$latest['insti_dealer_sell'], 1)
        ],
        'dealerRisk' => [
            'buy'  => (float)$latest['insti_dealer_risk_buy'],
            'sell' => (float)$latest['insti_dealer_risk_sell'],
            'net'  => round((float)$latest['insti_dealer_risk_buy'] - (float)$latest['insti_dealer_risk_sell'], 1)
        ]
    ];
    /*
 * ---------------------------------------------------------
 * 法人歷史資料
 * ---------------------------------------------------------
 * 先建立由舊 → 新的歷史序列，
 * 再計算三大法人買賣超 20 日均線。
 * 前 19 個交易日因不足 20 筆資料，
 * total20MA 會回傳 null。
 */
    $institutionalHistory = [];
    $institutionalRows = array_reverse($rows);
    foreach ($institutionalRows as $index => $row) {
        $totalNet = round((float)$row['insti_total_buy'] - (float)$row['insti_total_sell'], 1);
        $foreignNet = round((float)$row['insti_foreign_buy'] - (float)$row['insti_foreign_sell'], 1);
        $trustNet = round((float)$row['insti_trust_buy'] - (float)$row['insti_trust_sell'], 1);
        $dealerNet = round((float)$row['insti_dealer_buy'] - (float)$row['insti_dealer_sell'], 1);
        $dealerRiskNet = round((float)$row['insti_dealer_risk_buy'] - (float)$row['insti_dealer_risk_sell'], 1);
        /*
     * 三大法人買賣超 20 日均線
     * 使用目前這一天往前包含自己，
     * 共 20 個交易日計算平均。
     */
        $total20MA = null;
        if ($index >= 19) {
            $sum20 = 0;
            $count20 = 0;
            for ($i = $index - 19; $i <= $index; $i++) {
                $historyRow = $institutionalRows[$i];
                $historyTotalNet = (float)$historyRow['insti_total_buy'] - (float)$historyRow['insti_total_sell'];
                $sum20 += $historyTotalNet;
                $count20++;
            }
            if ($count20 === 20) $total20MA = round($sum20 / $count20, 1);
        }
        $institutionalHistory[] = [
            'date' => date('m/d', strtotime($row['trade_date'])),
            'total' => $totalNet,
            'total20MA' => $total20MA,
            'foreign' => $foreignNet,
            'trust' => $trustNet,
            'dealer' => $dealerNet,
            'dealerRisk' => $dealerRiskNet
        ];
    }
    /*
 * 最新一天的三大法人 20 日均線
 * 如果目前資料不足 20 個交易日，
 * 就維持 null。
 */
    $latestInstitutional20MA = null;
    if (!empty($institutionalHistory)) {
        $latestInstitutional20MA = $institutionalHistory[count($institutionalHistory) - 1]['total20MA'];
    }
    $institutional['total']['ma20'] = $latestInstitutional20MA;
    // =========================================================
    // 7. 今日市場訊號
    // 原則：
    // 1. 只顯示具有判讀價值的訊號
    // 2. 避免單純「有空單」這種每天重複出現的訊息
    // 3. 同時保留指數、期貨、情緒、法人四大類
    // =========================================================
    $signals = [];
    // ---------------------------------------------------------
    // 7-1. 指數趨勢
    // ---------------------------------------------------------
    if ($change20d !== null) {
        if ($change20d >= 5) {
            $signals[] = [
                'type' => 'bullish',
                'text' => '加權指數近20日漲幅明顯，大盤維持中期強勢'
            ];
        } elseif ($change20d >= 3) {
            $signals[] = [
                'type' => 'bullish',
                'text' => '加權指數維持中期上升趨勢'
            ];
        } elseif ($change20d <= -5) {
            $signals[] = [
                'type' => 'bearish',
                'text' => '加權指數近20日跌幅明顯，中期趨勢偏弱'
            ];
        } elseif ($change20d <= -3) {
            $signals[] = [
                'type' => 'bearish',
                'text' => '加權指數中期走勢偏弱'
            ];
        }
    }
    // ---------------------------------------------------------
    // 7-2. 外資大台期貨
    // ---------------------------------------------------------
    $txfNet = $futures['txf']['net'];
    if ($txfNet >= 30000) {
        $signals[] = [
            'type' => 'bullish',
            'text' => '外資大台期貨維持大量淨多單'
        ];
    } elseif ($txfNet >= 10000) {
        $signals[] = [
            'type' => 'bullish',
            'text' => '外資大台期貨維持淨多單'
        ];
    } elseif ($txfNet <= -50000) {
        $signals[] = [
            'type' => 'bearish',
            'text' => '外資大台期貨淨空單仍處高檔'
        ];
    } elseif ($txfNet <= -10000) {
        $signals[] = [
            'type' => 'bearish',
            'text' => '外資大台期貨維持淨空單'
        ];
    }
    // ---------------------------------------------------------
    // 7-3. 小台散戶
    // ---------------------------------------------------------
    if ($retailRatio !== null) {
        if ($retailRatio >= 30) {
            $signals[] = [
                'type' => 'bullish',
                'text' => '小台散戶明顯偏空，籌碼面對多方較有利'
            ];
        } elseif ($retailRatio >= 20) {
            $signals[] = [
                'type' => 'bullish',
                'text' => '小台散戶偏空，籌碼面對多方較有利'
            ];
        } elseif ($retailRatio <= -30) {
            $signals[] = [
                'type' => 'warning',
                'text' => '小台散戶多方部位明顯偏高，需留意市場過熱'
            ];
        } elseif ($retailRatio <= -20) {
            $signals[] = [
                'type' => 'warning',
                'text' => '小台散戶多方部位偏高，需留意市場過熱'
            ];
        }
    }
    // ---------------------------------------------------------
    // 7-4. P/C OI Ratio（改用近60日百分位排名，理由見 calculatePercentileRank() 註解）
    // ---------------------------------------------------------
    if ($putCallRatioPercentile !== null) {
        $pctLabel = round($putCallRatioPercentile) . '%';
        if ($putCallRatioPercentile >= 90) {
            $signals[] = [
                'type' => 'bullish',
                'text' => "選擇權 P/C OI Ratio 位於近60日相對高檔（百分位 {$pctLabel}），市場避險情緒明顯"
            ];
        } elseif ($putCallRatioPercentile >= 70) {
            $signals[] = [
                'type' => 'bullish',
                'text' => "選擇權 P/C OI Ratio 偏高（百分位 {$pctLabel}），市場情緒較為保守"
            ];
        } elseif ($putCallRatioPercentile <= 10) {
            $signals[] = [
                'type' => 'warning',
                'text' => "選擇權 P/C OI Ratio 位於近60日相對低檔（百分位 {$pctLabel}），市場樂觀程度偏高"
            ];
        } elseif ($putCallRatioPercentile <= 30) {
            $signals[] = [
                'type' => 'warning',
                'text' => "選擇權 P/C OI Ratio 偏低（百分位 {$pctLabel}），需留意市場過度樂觀"
            ];
        }
    }
    // ---------------------------------------------------------
    // 7-5. 法人籌碼
    // ---------------------------------------------------------
    $totalInstiNet = $institutional['total']['net'];
    $foreignInstiNet = $institutional['foreign']['net'];
    $trustInstiNet = $institutional['trust']['net'];
    if ($foreignInstiNet >= 300) {
        $signals[] = [
            'type' => 'bullish',
            'text' => '外資現貨單日大幅買超，法人籌碼偏多'
        ];
    } elseif ($foreignInstiNet <= -300) {
        $signals[] = [
            'type' => 'bearish',
            'text' => '外資現貨單日大幅賣超，法人籌碼偏空'
        ];
    }
    if ($trustInstiNet >= 100) {
        $signals[] = [
            'type' => 'bullish',
            'text' => '投信單日明顯買超'
        ];
    } elseif ($trustInstiNet <= -100) {
        $signals[] = [
            'type' => 'bearish',
            'text' => '投信單日明顯賣超'
        ];
    }
    if ($totalInstiNet >= 300) {
        $signals[] = [
            'type' => 'bullish',
            'text' => '三大法人單日合計明顯買超'
        ];
    } elseif ($totalInstiNet <= -300) {
        $signals[] = [
            'type' => 'bearish',
            'text' => '三大法人單日合計明顯賣超'
        ];
    }
    // =========================================================
    // 8. 大盤環境評分
    // 總分 100
    // 指數趨勢   35
    // 外資期貨   25
    // 市場情緒   20
    // 法人籌碼   20
    // 注意：
    // 目前歷史資料尚少，因此只使用當下可可靠判斷的數值。未來資料累積後，再加入「連續買超／連續淨空單」等因素。
    // =========================================================
    $indexScore = 0;
    $futuresScore = 0;
    $sentimentScoreFinal = 0;
    $institutionalScore = 0;
    // =========================================================
    // 8-1. 指數趨勢：35分
    // =========================================================
    // 今日漲跌：5分
    if ($changePercent !== null) {
        if ($changePercent >= 1.0) {
            $indexScore += 5;
        } elseif ($changePercent >= 0.3) {
            $indexScore += 3;
        } elseif ($changePercent > -0.3) {
            // 接近持平
            $indexScore += 0;
        } elseif ($changePercent > -1.0) {
            $indexScore -= 3;
        } else {
            $indexScore -= 5;
        }
    }
    // 5日趨勢：10分
    if ($change5d !== null) {
        if ($change5d >= 3) {
            $indexScore += 10;
        } elseif ($change5d >= 1) {
            $indexScore += 6;
        } elseif ($change5d > -1) {
            $indexScore += 0;
        } elseif ($change5d > -3) {
            $indexScore -= 6;
        } else {
            $indexScore -= 10;
        }
    }
    // 20日趨勢：20分
    if ($change20d !== null) {
        if ($change20d >= 5) {
            $indexScore += 20;
        } elseif ($change20d >= 3) {
            $indexScore += 15;
        } elseif ($change20d >= 0) {
            $indexScore += 8;
        } elseif ($change20d > -3) {
            $indexScore -= 8;
        } elseif ($change20d > -5) {
            $indexScore -= 15;
        } else {
            $indexScore -= 20;
        }
    }
    // 確保在 -35 ～ +35
    $indexScore = max(-35, min(35, $indexScore));
    // =========================================================
    // 8-2. 外資期貨：25分
    // TXF → 15
    // MXF → 6
    // TMF → 4
    // =========================================================
    // 大台 TXF：15分
    if ($futures['txf']['net'] >= 30000) {
        $futuresScore += 15;
    } elseif ($futures['txf']['net'] >= 10000) {
        $futuresScore += 10;
    } elseif ($futures['txf']['net'] > 0) {
        $futuresScore += 5;
    } elseif ($futures['txf']['net'] <= -50000) {
        $futuresScore -= 15;
    } elseif ($futures['txf']['net'] <= -10000) {
        $futuresScore -= 10;
    } else {
        $futuresScore -= 5;
    }
    // 小台 MXF：6分
    if ($futures['mxf']['net'] >= 3000) {
        $futuresScore += 6;
    } elseif ($futures['mxf']['net'] > 0) {
        $futuresScore += 3;
    } elseif ($futures['mxf']['net'] <= -3000) {
        $futuresScore -= 6;
    } else {
        $futuresScore -= 3;
    }
    // 微台 TMF：4分
    if ($futures['tmf']['net'] >= 10000) {
        $futuresScore += 4;
    } elseif ($futures['tmf']['net'] > 0) {
        $futuresScore += 2;
    } elseif ($futures['tmf']['net'] <= -10000) {
        $futuresScore -= 4;
    } else {
        $futuresScore -= 2;
    }
    $futuresScore = max(-25, min(25, $futuresScore));
    // =========================================================
    // 8-3. 市場情緒：20分
    // 小台散戶：10
    // P/C：10
    // =========================================================
    // 小台散戶：10分
    if ($retailRatio !== null) {
        if ($retailRatio >= 30) {
            $sentimentScoreFinal += 10;
        } elseif ($retailRatio >= 15) {
            $sentimentScoreFinal += 5;
        } elseif ($retailRatio > -15) {
            $sentimentScoreFinal += 0;
        } elseif ($retailRatio > -30) {
            $sentimentScoreFinal -= 5;
        } else {
            $sentimentScoreFinal -= 10;
        }
    }
    // P/C OI：10分（改用近60日百分位排名，理由見 calculatePercentileRank() 註解）
    if ($putCallRatioPercentile !== null) {
        if ($putCallRatioPercentile >= 90) {
            $sentimentScoreFinal += 10;
        } elseif ($putCallRatioPercentile >= 70) {
            $sentimentScoreFinal += 5;
        } elseif ($putCallRatioPercentile > 30) {
            $sentimentScoreFinal += 0;
        } elseif ($putCallRatioPercentile > 10) {
            $sentimentScoreFinal -= 5;
        } else {
            $sentimentScoreFinal -= 10;
        }
    }
    $sentimentScoreFinal = max(-20, min(20, $sentimentScoreFinal));
    // =========================================================
    // 8-4. 法人籌碼：20分
    // 三大法人：3
    // 外資：7
    // 投信：4
    // 自營商：3
    // 避險：3
    // =========================================================
    // 三大法人：3分
    if ($institutional['total']['net'] >= 200) {
        $institutionalScore += 3;
    } elseif ($institutional['total']['net'] >= 50) {
        $institutionalScore += 2;
    } elseif ($institutional['total']['net'] > 0) {
        $institutionalScore += 1;
    } elseif ($institutional['total']['net'] <= -200) {
        $institutionalScore -= 3;
    } elseif ($institutional['total']['net'] <= -50) {
        $institutionalScore -= 2;
    } else {
        $institutionalScore -= 1;
    }
    // 外資：7分
    if ($institutional['foreign']['net'] >= 300) {
        $institutionalScore += 7;
    } elseif ($institutional['foreign']['net'] >= 100) {
        $institutionalScore += 4;
    } elseif ($institutional['foreign']['net'] > 0) {
        $institutionalScore += 2;
    } elseif ($institutional['foreign']['net'] <= -300) {
        $institutionalScore -= 7;
    } elseif ($institutional['foreign']['net'] <= -100) {
        $institutionalScore -= 4;
    } else {
        $institutionalScore -= 2;
    }
    // 投信：4分
    if ($institutional['trust']['net'] >= 100) {
        $institutionalScore += 4;
    } elseif ($institutional['trust']['net'] > 0) {
        $institutionalScore += 2;
    } elseif ($institutional['trust']['net'] <= -100) {
        $institutionalScore -= 4;
    } else {
        $institutionalScore -= 2;
    }
    // 自營商：3分
    if ($institutional['dealer']['net'] >= 100) {
        $institutionalScore += 3;
    } elseif ($institutional['dealer']['net'] > 0) {
        $institutionalScore += 1;
    } elseif ($institutional['dealer']['net'] <= -100) {
        $institutionalScore -= 3;
    } else {
        $institutionalScore -= 1;
    }
    // 自營商避險：3分
    if ($institutional['dealerRisk']['net'] >= 100) {
        $institutionalScore += 3;
    } elseif ($institutional['dealerRisk']['net'] > 0) {
        $institutionalScore += 1;
    } elseif ($institutional['dealerRisk']['net'] <= -100) {
        $institutionalScore -= 3;
    } else {
        $institutionalScore -= 1;
    }
    $institutionalScore = max(-20, min(20, $institutionalScore));
    // =========================================================
    // 8-5. 最終分數
    // 各區間原本是 -35～+35、-25～+25...
    // 轉成 0～100。
    // =========================================================
    $rawScore =
        $indexScore +
        $futuresScore +
        $sentimentScoreFinal +
        $institutionalScore;
    // rawScore 範圍：-100 ～ +100
    $score = round(($rawScore + 100) / 2);
    $score = max(0, min(100, $score));
    // =========================================================
    // 8-6. 大盤趨勢
    // =========================================================
    if ($score >= 70) {
        $trend = '🟢 偏多';
    } elseif ($score >= 55) {
        $trend = '🟢 稍偏多';
    } elseif ($score >= 45) {
        $trend = '🟡 中性';
    } elseif ($score >= 30) {
        $trend = '🔴 稍偏空';
    } else {
        $trend = '🔴 偏空';
    }
    // =========================================================
    // 8-7. 分項評分
    //
    // 提供前端未來顯示「為什麼是這個分數」。
    // =========================================================
    $scoreDetail = [
        'index' => [
            'score' => $indexScore,
            'max' => 35
        ],
        'futures' => [
            'score' => $futuresScore,
            'max' => 25
        ],
        'sentiment' => [
            'score' => $sentimentScoreFinal,
            'max' => 20
        ],
        'institutional' => [
            'score' => $institutionalScore,
            'max' => 20
        ]
    ];
    // =========================================================
    // 9. 統一回傳前端 JSON
    // =========================================================
    $return = [
        'date' => $targetDate,
        'score' => $score,
        'trend' => $trend,
        'scoreDetail' => $scoreDetail,
        'index' => [
            'close' => $close,
            'changePercent' => $changePercent,
            'change5d' => $change5d,
            'change20d' => $change20d,
            'change60d' => $change60d,
            'history' => $indexHistory
        ],
        'futures' => $futures,
        'sentiment' => [
            'retailRatio' => $retailRatio,
            'putCallRatio' => $putCallRatio,
            'putCallRatioPercentile' => $putCallRatioPercentile,
            'trend' => $sentimentTrend,
            'history' => $sentimentHistory
        ],
        'institutional' => [
            'total' => $institutional['total'],
            'foreign' => $institutional['foreign'],
            'trust' => $institutional['trust'],
            'dealer' => $institutional['dealer'],
            'dealerRisk' => $institutional['dealerRisk'],
            'history' => $institutionalHistory
        ],
        'signals' => $signals
    ];
    createJsonFile($pdo, 'marketTrend', $return, 'data', false);
}

// ETF
function getComponent(string $targetDate, string $etf_id): array
{
    $jsonFile = "etf_componet_{$etf_id}.json";
    if (file_exists($jsonFile)) {
        $jsonStr = file_get_contents($jsonFile);
        $details = [];
        $amount = 0;
        $totalAmount = 0;
        if (in_array($etf_id, ['00981A', '00403A'])) {
            $data = json_decode($jsonStr, true);
            foreach ($data as $item) {
                if ($item['AssetName'] === '股票') {
                    $details = $item['Details'];
                    $value = (int)$item['Value'];
                }
            }
            foreach ($details as $detail) {
                $itemDate = substr($detail['EditTime'], 0, 10);
                if ($itemDate !== $targetDate) throw new RuntimeException("{$etf_id}資料未完全更新");
                $totalAmount += (int)$detail['Amount'];
            }
            if (isset($value) && $value !== $totalAmount) throw new RuntimeException("{$etf_id}總市值不符");
            $results = [];
            foreach ($details as $stock) {
                $results[] = [
                    'stock_id' => (string)$stock['DetailCode'],
                    'amount' => (int)$stock['Share'],
                    'weight' => (float)$stock['NavRate'],
                ];
            }
            return $results;
        } elseif (in_array($etf_id, ['00991A'])) {
            $data = json_decode($jsonStr, true)['result'][0];
            if ($data['dDate'] !== str_replace("-", "/", $targetDate)) throw new RuntimeException("{$etf_id}資料未完全更新");
            foreach ($data['detail'] as $item) {
                if ($item['ftype'] === '股票') {
                    $details[] = $item;
                    $totalAmount += (int)str_replace(",", "", $item['mvalue']);
                }
            }
            foreach ($data['result'] as $item) {
                if ($item['ftype'] === '股票') {
                    $amount = (int)str_replace(",", "", $item['tot_mvalue']);
                    if ($amount !== $totalAmount) throw new RuntimeException("{$etf_id}總市值不符");
                }
            }
            $results = [];
            foreach ($details as $stock) {
                $results[] = [
                    'stock_id' => (string)$stock['stockid'],
                    'amount' => (int)str_replace(",", "", $stock['qshare']),
                    'weight' => (float)str_replace("%", "", $stock['prate_addaccint']),
                ];
            }
            return $results;
        }
    }
    throw new RuntimeException("查詢不到{$etf_id}成分股資料");
}

function insertComponent(PDO $pdo, string $targetDate, string $etf_id, array $data): void
{
    try {
        $pdo->beginTransaction();
        $sql = "INSERT INTO etf_component
                (trade_date, etf_id, stock_id, amount, weight)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                amount = VALUES(amount),
                weight = VALUES(weight)";
        $stmt = $pdo->prepare($sql);
        foreach ($data as $row) {
            $stmt->execute([
                $targetDate,
                $etf_id,
                $row['stock_id'],
                $row['amount'],
                $row['weight']
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw new RuntimeException("{$targetDate} {$etf_id} 成分股資料新增失敗: " . $e->getMessage());
    }
}

function analyzeMultiPeriodChanges(PDO $pdo, string $targetDate, string $etf_id): array
{
    try {
        $stocksMap = getStocksMap();
        $intervals = [1, 5, 10, 20, 60];
        $compareDates = [];
        foreach ($intervals as $days) {
            $dateSql = "SELECT DISTINCT trade_date FROM etf_component
                        WHERE trade_date < :targetDate AND etf_id = :etf_id ORDER BY trade_date DESC LIMIT :offset, 1";
            $dateStmt = $pdo->prepare($dateSql);
            $dateStmt->bindValue(':targetDate', $targetDate, PDO::PARAM_STR);
            $dateStmt->bindValue(':etf_id', $etf_id, PDO::PARAM_STR);
            $dateStmt->bindValue(':offset', (int)($days - 1), PDO::PARAM_INT);
            $dateStmt->execute();
            $found = $dateStmt->fetchColumn();
            $compareDates[$days] = $found ?: '1900-01-01';
        }
        $sql = "
            SELECT 
                all_ids.stock_id,
                MAX(IFNULL(curr.amount, 0)) as amount,
                MAX(IFNULL(curr.weight, 0)) as weight,
                MAX(IFNULL(d1.amount, 0)) as prev_amount,
                (MAX(IFNULL(curr.amount, 0)) - MAX(IFNULL(d1.amount, 0))) as diff1,
                (MAX(IFNULL(curr.amount, 0)) - MAX(IFNULL(d5.amount, 0))) as diff5,
                (MAX(IFNULL(curr.amount, 0)) - MAX(IFNULL(d10.amount, 0))) as diff10,
                (MAX(IFNULL(curr.amount, 0)) - MAX(IFNULL(d20.amount, 0))) as diff20,
                (MAX(IFNULL(curr.amount, 0)) - MAX(IFNULL(d60.amount, 0))) as diff60
            FROM (
                SELECT stock_id FROM etf_component WHERE trade_date = :targetDate AND etf_id = :etf_id
                UNION SELECT stock_id FROM etf_component WHERE trade_date = :d1 AND etf_id = :etf_id
                UNION SELECT stock_id FROM etf_component WHERE trade_date = :d5 AND etf_id = :etf_id
                UNION SELECT stock_id FROM etf_component WHERE trade_date = :d10 AND etf_id = :etf_id
                UNION SELECT stock_id FROM etf_component WHERE trade_date = :d20 AND etf_id = :etf_id
                UNION SELECT stock_id FROM etf_component WHERE trade_date = :d60 AND etf_id = :etf_id
            ) all_ids
            LEFT JOIN etf_component curr ON all_ids.stock_id = curr.stock_id AND curr.trade_date = :targetDate AND curr.etf_id = :etf_id
            LEFT JOIN etf_component d1 ON all_ids.stock_id = d1.stock_id AND d1.trade_date = :d1 AND d1.etf_id = :etf_id
            LEFT JOIN etf_component d5 ON all_ids.stock_id = d5.stock_id AND d5.trade_date = :d5 AND d5.etf_id = :etf_id
            LEFT JOIN etf_component d10 ON all_ids.stock_id = d10.stock_id AND d10.trade_date = :d10 AND d10.etf_id = :etf_id
            LEFT JOIN etf_component d20 ON all_ids.stock_id = d20.stock_id AND d20.trade_date = :d20 AND d20.etf_id = :etf_id
            LEFT JOIN etf_component d60 ON all_ids.stock_id = d60.stock_id AND d60.trade_date = :d60 AND d60.etf_id = :etf_id
            GROUP BY all_ids.stock_id
            ORDER BY weight DESC, amount DESC, all_ids.stock_id ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':targetDate', $targetDate);
        $stmt->bindValue(':etf_id', $etf_id);
        $stmt->bindValue(':d1', $compareDates[1]);
        $stmt->bindValue(':d5', $compareDates[5]);
        $stmt->bindValue(':d10', $compareDates[10]);
        $stmt->bindValue(':d20', $compareDates[20]);
        $stmt->bindValue(':d60', $compareDates[60]);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) throw new RuntimeException("查詢不到 {$etf_id} 成分股歷史資料");
        $finalData = [];
        $new = [];
        $eliminate = [];
        $increase = [];
        $decrease = [];
        $constant = [];
        foreach ($rows as $item) {
            $currAmount = (int)$item['amount'];
            $prevAmount = (int)$item['prev_amount'];
            $diff1 = (int)$item['diff1'];
            $stockName = ' ' . ($stocksMap[$item['stock_id']]['stock_name'] ?? '未知股票');
            $note = '';
            if ($prevAmount == 0 && $currAmount > 0) {
                $note = "新增";
                $new[] = (string)$item['stock_id'] . (string)$stockName;
            } elseif ($prevAmount > 0 && $currAmount == 0) {
                $note = "剔除";
                $eliminate[] = (string)$item['stock_id'] . (string)$stockName;
            } elseif ($diff1 > 0) {
                $note = "增持";
                $increase[] = (string)$item['stock_id'] . (string)$stockName;
            } elseif ($diff1 < 0) {
                $note = "減持";
                $decrease[] = (string)$item['stock_id'] . (string)$stockName;
            } elseif ($diff1 == 0 && $currAmount != 0) {
                $note = "無變動";
                $constant[] = (string)$item['stock_id'] . (string)$stockName;
            }
            if ($prevAmount != 0 || $currAmount != 0) {
                $finalData[] = [
                    'stock_id'   => (string)$item['stock_id'],
                    'stock_name' => (string)$stockName,
                    'note'       => $note,
                    'amount'     => (float)($currAmount / 1000),
                    'weight'     => (float)$item['weight'],
                    'diff1'      => (float)($diff1 / 1000),
                    'diff5'      => (float)((int)$item['diff5'] / 1000),
                    'diff10'     => (float)((int)$item['diff10'] / 1000),
                    'diff20'     => (float)((int)$item['diff20'] / 1000),
                    'diff60'     => (float)((int)$item['diff60'] / 1000)
                ];
            }
        }
        $incCount = count($increase);
        $decCount = count($decrease);
        $conCount = count($constant);
        $notificationStr = "{$etf_id}成分股今日變動\n"
            . "增持共 {$incCount} 檔: " . implode(', ', $increase) . "\n"
            . "減持共 {$decCount} 檔: " . implode(', ', $decrease) . "\n"
            . "無變動共 {$conCount} 檔\n";
        if (count($eliminate) > 0) $notificationStr .= sprintf("剔除共 %d 檔: %s\n", count($eliminate), implode(', ', $eliminate));
        if (count($new) > 0) $notificationStr .= sprintf("新納入共 %d 檔: %s\n", count($new), implode(', ', $new));
        return [$finalData, $notificationStr];
    } catch (Throwable $e) {
        throw new RuntimeException("Database Error: " . $e->getMessage());
    }
}

function getEtfComponentChartData(PDO $pdo, string $etfId, string $targetDate, array $stockIds): array
{
    if (empty($stockIds)) return ['date' => $targetDate, 'stocks' => []];
    // 步驟 1：先抓出該 ETF 在 $targetDate 之前（含）的最近 60 個實際交易日
    $dateSql = "
        SELECT DISTINCT trade_date 
        FROM etf_component
        WHERE etf_id = ? AND trade_date <= ? 
        ORDER BY trade_date DESC 
        LIMIT 60
    ";
    $stmt = $pdo->prepare($dateSql);
    $stmt->execute([$etfId, $targetDate]);
    $recentDates = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (empty($recentDates)) return ['date' => $targetDate, 'stocks' => []];
    $recentDates = array_reverse($recentDates);
    // 步驟 2：利用剛才找出的精準 60 個交易日，去撈取股票資料
    $stockPlaceholders = implode(',', array_fill(0, count($stockIds), '?'));
    $datePlaceholders = implode(',', array_fill(0, count($recentDates), '?'));
    $sql = "
        SELECT
            ec.stock_id stock_id,
            ec.trade_date trade_date,
            ec.amount amount,
            sh.close_price close_price_twse,
            shx.close_price close_price_tpex
        FROM etf_component ec
        LEFT JOIN stock_history sh
            ON sh.trade_date = ec.trade_date
           AND sh.stock_id = ec.stock_id
        LEFT JOIN TPEx_stock_history shx
            ON shx.trade_date = ec.trade_date
           AND shx.stock_id = ec.stock_id
        WHERE ec.stock_id IN ($stockPlaceholders)
          AND ec.trade_date IN ($datePlaceholders)
          AND ec.etf_id = ?
        ORDER BY ec.trade_date ASC, ec.stock_id ASC
    ";
    $stmt = $pdo->prepare($sql);
    $params = array_merge($stockIds, $recentDates, [$etfId]);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $dbData = [];
    foreach ($rows as $row) {
        $dbData[$row['stock_id']][$row['trade_date']] = $row;
    }
    // 步驟 3：開始建立標準的 60 天對齊結構
    $stocks = [];
    foreach ($stockIds as $stockId) {
        $stocks[$stockId] = [
            'stockId' => $stockId,
            'series' => []
        ];
        foreach ($recentDates as $date) {
            if (isset($dbData[$stockId][$date])) {
                $row = $dbData[$stockId][$date];
                $stocks[$stockId]['series'][] = [
                    "date"   => $date,
                    "stock_id" => $stockId,
                    "price"  => (float)($row['close_price_twse'] ?? $row['close_price_tpex'] ?? null),
                    "amount" => $row['amount'] !== null ? $row['amount'] / 1000 : 0
                ];
            } else {
                $stocks[$stockId]['series'][] = [
                    "date"   => $date,
                    "stock_id" => $stockId,
                    "price"  => null,  // 填 null，前端圖表線段會自動斷開或不顯示
                    "amount" => 0
                ];
            }
        }
    }
    return [
        'date' => $targetDate,
        'stocks' => $stocks
    ];
}

// 產業概念
function getIndustryMap(): array
{
    static $industry = null;
    if ($industry === null) $industry = json_decode(file_get_contents('data/industry_code.json'), true);
    return $industry;
}

function getStockProfileTSE(PDO $pdo): ?array
{
    $stocksTSE = [];
    $industry = getIndustryMap();
    $url = "https://openapi.twse.com.tw/v1/opendata/t187ap03_L";
    for ($i = 1; $i <= 3; $i++) {
        $data = fetchUrl($url);
        if (isset($data['status']) && $data['status'] === 'error') {
            $errorMsg = $data['msg'] ?? '未知錯誤';
            writeLog($pdo, 'getStockProfileTSE', "證交所回傳錯誤訊息：{$errorMsg}, 準備執行第 {$i} 次重試", 'warning');
            continue;
        }
        if (!is_array($data) || empty($data)) {
            writeLog($pdo, 'getStockProfileTSE', "證交所回傳資料格式異常或無資料, 準備執行第 {$i} 次重試", 'warning');
            continue;
        }
        foreach ($data as $v) {
            if (isset($v['公司代號'], $v['公司簡稱'])) {
                $stocksTSE[$v['公司代號']] = [
                    'stock_id' => $v['公司代號'],
                    'stock_name' => $v['公司簡稱'],
                    'stock_type' => 'TSE',
                    'industry'   => $industry[(string)($v['產業別'] ?? '')] ?? ''
                ];
            }
        }
        return $stocksTSE;
    }
    writeLog($pdo, 'getStockProfileTSE', "執行 3 次失敗,退出", 'error');
    return null;
}

function getStockProfileTPEx(PDO $pdo): ?array
{
    $stocksOTC = [];
    $industry = getIndustryMap();
    $url = "https://www.tpex.org.tw/openapi/v1/mopsfin_t187ap03_O";
    for ($i = 1; $i <= 3; $i++) {
        $data = fetchUrl($url);
        if (isset($data['status']) && $data['status'] === 'error') {
            $errorMsg = $data['msg'] ?? '未知錯誤';
            writeLog($pdo, 'getStockProfileTPEx', "證交所回傳錯誤訊息：{$errorMsg}, 準備執行第 {$i} 次重試", 'warning');
            continue;
        }
        if (!is_array($data) || empty($data)) {
            writeLog($pdo, 'getStockProfileTPEx', "證交所回傳資料格式異常或無資料, 準備執行第 {$i} 次重試", 'warning');
            continue;
        }
        foreach ($data as $v) {
            if (isset($v['SecuritiesCompanyCode'], $v['CompanyAbbreviation'])) {
                $stocksOTC[$v['SecuritiesCompanyCode']] = [
                    'stock_id' => $v['SecuritiesCompanyCode'],
                    'stock_name' => $v['CompanyAbbreviation'],
                    'stock_type' => 'TPEx',
                    'industry'   => $industry[(string)($v['SecuritiesIndustryCode'] ?? '')] ?? ''
                ];
            }
        }
        return $stocksOTC;
    }
    writeLog($pdo, 'getStockProfileTPEx', "執行 3 次失敗,退出", 'error');
    return null;
}

function getStockProfileESM(PDO $pdo): ?array
{
    $stocksESM = [];
    $industry = getIndustryMap();
    $url = "https://www.tpex.org.tw/openapi/v1/mopsfin_t187ap03_R";
    for ($i = 1; $i <= 3; $i++) {
        $data = fetchUrl($url);
        if (isset($data['status']) && $data['status'] === 'error') {
            $errorMsg = $data['msg'] ?? '未知錯誤';
            writeLog($pdo, 'getStockProfileESM', "證交所回傳錯誤訊息：{$errorMsg}, 準備執行第 {$i} 次重試", 'warning');
            continue;
        }
        if (!is_array($data) || empty($data)) {
            writeLog($pdo, 'getStockProfileESM', "證交所回傳資料格式異常或無資料, 準備執行第 {$i} 次重試", 'warning');
            continue;
        }
        foreach ($data as $v) {
            if (isset($v['SecuritiesCompanyCode'], $v['CompanyAbbreviation'])) {
                $stocksESM[$v['SecuritiesCompanyCode']] = [
                    'stock_id' => $v['SecuritiesCompanyCode'],
                    'stock_name' => $v['CompanyAbbreviation'],
                    'stock_type' => 'ESM',
                    'industry'   => $industry[(string)($v['SecuritiesIndustryCode'] ?? '')] ?? ''
                ];
            }
        }
        return $stocksESM;
    }
    writeLog($pdo, 'getStockProfileESM', "執行 3 次失敗,退出", 'error');
    return null;
}

function getStockProfileETF(PDO $pdo): ?array
{
    $stocksETF = [];
    $url = "https://openapi.twse.com.tw/v1/opendata/t187ap47_L";
    for ($i = 1; $i <= 3; $i++) {
        $data = fetchUrl($url);
        if (isset($data['status']) && $data['status'] === 'error') {
            $errorMsg = $data['msg'] ?? '未知錯誤';
            writeLog($pdo, 'getStockProfileETF', "證交所回傳錯誤訊息：{$errorMsg}, 準備執行第 {$i} 次重試", 'warning');
            continue;
        }
        if (!is_array($data) || empty($data)) {
            writeLog($pdo, 'getStockProfileETF', "證交所回傳資料格式異常或無資料, 準備執行第 {$i} 次重試", 'warning');
            continue;
        }
        foreach ($data as $v) {
            if (isset($v['基金代號'], $v['基金簡稱'])) {
                $stocksETF[$v['基金代號']] = [
                    'stock_id' => $v['基金代號'],
                    'stock_name' => $v['基金簡稱'],
                    'stock_type' => 'ETF',
                    'industry'   => ''
                ];
            }
        }
        return $stocksETF;
    }
    writeLog($pdo, 'getStockProfileETF', "執行 3 次失敗,退出", 'error');
    return null;
}

function updateIndustry(PDO $pdo, array $stocks): void
{
    $num = count($stocks);
    $pdo->beginTransaction();
    try {
        foreach (array_chunk($stocks, 500) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $row) {
                $values[] = "(?, ?, ?, ?)";
                $params[] = $row['stock_id'];
                $params[] = $row['stock_name'];
                $params[] = $row['stock_type'];
                $params[] = $row['industry'];
            }
            $sql = "
                INSERT INTO stock_profile
                (stock_id, stock_name, stock_type, industry)
                VALUES " . implode(',', $values) . "
                ON DUPLICATE KEY UPDATE
                    stock_name = VALUES(stock_name),
                    stock_type = VALUES(stock_type),
                    industry   = VALUES(industry)
            ";
            $pdo->prepare($sql)->execute($params);
        }
        $pdo->commit();
        writeLog($pdo, 'updateIndustry', "產業別 更新完成,共更新 {$num} 筆", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw new RuntimeException("[updateIndustry] " . $e->getMessage(), 0, $e);
    }
}

function updateSubIndustry(PDO $pdo, array $stocks): void
{
    $stockList = array_column($stocks, 'stock_id');
    if (empty($stockList)) return;
    // 1. 先刪除舊資料（這部分可以保持一次性處理，效率較高）
    try {
        $placeholders = implode(',', array_fill(0, count($stockList), '?'));
        $sqlDelete = "DELETE FROM stock_sub_industry WHERE stock_id IN ($placeholders)";
        $stmtDelete = $pdo->prepare($sqlDelete);
        $stmtDelete->execute($stockList);
    } catch (Throwable $e) {
        throw new RuntimeException("[updateSubIndustry Delete Error] " . $e->getMessage(), 0, $e);
    }
    // 2. 設定併發數量 (例如每次同時抓 15 檔，避免被對方網站封鎖)
    $concurrency = 15;
    $stockChunks = array_chunk($stocks, $concurrency, true);
    $totalInsertCount = 0;
    foreach ($stockChunks as $chunk) {
        $mh = curl_multi_init();
        $handlers = [];
        foreach ($chunk as $stockId => $stock) {
            $url = "https://ic.tpex.org.tw/company_chain.php?stk_code=" . $stock['stock_id'];
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);
            curl_multi_add_handle($mh, $ch);
            $handlers[$stock['stock_id']] = $ch;
        }
        $running = null;
        do {
            curl_multi_exec($mh, $running);
            if (curl_multi_select($mh) === -1) {
                usleep(10000);
            }
        } while ($running > 0);
        // 3. 解析與寫入資料 (每一批完成就寫入，並用小交易包起來)
        $pdo->beginTransaction();
        try {
            $allValues = [];
            $allParams = [];
            foreach ($handlers as $stockId => $ch) {
                $html = curl_multi_getcontent($ch);
                $curlError = curl_error($ch);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                if ($html === false || trim($html) == '') {
                    writeLog($pdo, 'updateSubIndustry', "【次產業】代號 {$stockId} 抓取失敗或為空：{$curlError}", 'warning');
                    continue;
                }
                // 解析 HTML
                libxml_use_internal_errors(true);
                $dom = new DOMDocument();
                @$dom->loadHTML($html); // 加 @ 隱藏 HTML5 標籤不規範的警告
                $xpath = new DOMXPath($dom);
                $nodes = $xpath->query('//h4[a[contains(@href,"introduce.php")]]');
                $subIndustries = [];
                foreach ($nodes as $node) {
                    $text = html_entity_decode(trim($node->textContent));
                    $parts = explode('>', $text);
                    if (count($parts) < 2) continue;
                    $subIndustry = trim(end($parts));
                    if ($subIndustry != '') {
                        $subIndustries[] = $subIndustry;
                    }
                }
                $subIndustries = array_values(array_unique($subIndustries));
                if (!empty($subIndustries)) {
                    foreach ($subIndustries as $subIndustry) {
                        $allValues[] = "(?, ?)";
                        $allParams[] = $stockId;
                        $allParams[] = $subIndustry;
                    }
                }
            }
            if (!empty($allValues)) {
                $sql = "INSERT INTO stock_sub_industry (stock_id, sub_industry) VALUES " . implode(',', $allValues);
                $stmt = $pdo->prepare($sql);
                $stmt->execute($allParams);
                $totalInsertCount += $stmt->rowCount();
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            writeLog($pdo, 'updateSubIndustry', "批次寫入失敗: " . $e->getMessage(), 'error');
        }
        curl_multi_close($mh);
        usleep(200000);
    }
    writeLog($pdo, 'updateSubIndustry', "次產業 更新完成,共更新 {$totalInsertCount} 筆", 'success');
}
function updateConcept(PDO $pdo, array $stocks): void
{
    $stockList = array_filter(array_column($stocks, 'stock_id'));
    if (empty($stockList)) return;
    $pdo->beginTransaction();
    try {
        // 先刪除舊資料
        $placeholders = implode(',', array_fill(0, count($stockList), '?'));
        $sqlDelConcept = "DELETE FROM stock_concept WHERE stock_id IN ($placeholders)";
        $stmtDelConcept = $pdo->prepare($sqlDelConcept);
        $stmtDelConcept->execute($stockList);
        // 取得概念
        $url = "https://www.moneydj.com/Z/ZG/ZGE/ZGE_E_E.djhtm";
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/138.0 Safari/537.36');
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: text/html,application/xhtml+xml', 'Accept-Language: zh-TW,zh;q=0.9']);
        curl_setopt($ch, CURLOPT_ENCODING, '');
        $html = curl_exec($ch);
        curl_close($ch);
        if ($html === false) throw new RuntimeException("無法取得 MoneyDJ 分類主頁面");
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML($html);
        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//select[@name="M1"]/option');
        $result = [];
        foreach ($nodes as $node) {
            $value = trim($node->getAttribute('value'));
            $name = str_replace("概念股", "", trim($node->textContent));
            if ($value !== '') {
                $result[] = [
                    'concept_id' => $value,
                    'concept_name' => $name,
                ];
            }
        }
        $totalInsertCount = 0;
        $stockMap = array_flip($stockList);
        $allValues = [];
        $allParams = [];
        foreach ($result as $k => $v) {
            $url = "https://www.moneydj.com/z/zg/zge_" . $v['concept_id'] . "_1.djhtm";
            for ($retry = 1; $retry <= 3; $retry++) {
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 60);
                curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/138.0 Safari/537.36');
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: text/html,application/xhtml+xml', 'Accept-Language: zh-TW,zh;q=0.9']);
                curl_setopt($ch, CURLOPT_ENCODING, '');
                $html = curl_exec($ch);
                $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error = curl_error($ch);
                curl_close($ch);
                if ($http == 200 && $html !== false) break;
                if ($retry < 3) sleep(5);
            }
            if ($html === false || $http != 200) throw new RuntimeException("HTTP={$http} Error={$error} 無法取得分類成分股，分類：{$v['concept_name']}");
            $c = [];
            $a = explode("GenLink2stk('AS", $html);
            foreach ($a as $i => $b) {
                if ($i == 0) continue;
                $c[] = substr($b, 0, 4);
            }
            $c = array_values(array_unique($c));
            foreach ($c as $stock_id) {
                if (!isset($stockMap[$stock_id])) continue;
                $allValues[] = "(?, ?)";
                $allParams[] = $stock_id;
                $allParams[] = $v['concept_name'];
            }
            usleep(random_int(300000, 800000));
        }
        if (!empty($allValues)) {
            $sql = "INSERT IGNORE INTO stock_concept(stock_id, concept)VALUES " . implode(',', $allValues);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($allParams);
            $totalInsertCount = $stmt->rowCount();
        }
        $pdo->commit();
        writeLog($pdo, 'updateConcept', "概念股 更新完成,共更新 {$totalInsertCount} 筆", 'success');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw new RuntimeException("[updateConcept] " . $e->getMessage(), 0, $e);
    }
}

function updateStockProfile(PDO $pdo): void
{
    $start_time = microtime(true);
    writeLog($pdo, 'updateStockProfile', '開始更新基本資料及產業別及次產業概念', 'start');
    try {
        $stocksTSE = null;
        $stocksTPEx = null;
        $stocksESM = null;
        $stocksETF = null;
        for ($i = 1; $i <= 10; $i++) {
            if (empty($stocksTSE)) $stocksTSE = getStockProfileTSE($pdo);
            if (empty($stocksTPEx)) $stocksTPEx = getStockProfileTPEx($pdo);
            if (empty($stocksESM)) $stocksESM = getStockProfileESM($pdo);
            if (empty($stocksETF)) $stocksETF = getStockProfileETF($pdo);
            if (!empty($stocksTSE) && !empty($stocksTPEx) && !empty($stocksESM) && !empty($stocksETF)) {
                break;
            } else {
                if ($i <= 9) {
                    writeLog($pdo, 'updateStockProfile', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 60秒後重試", 'warning');
                    sleep(60);
                } else {
                    writeLog($pdo, 'updateStockProfile', "第 {$i}/10 次抓取完成, 尚有缺漏資料, 停止重試, 退出更新基本資料", 'error');
                    exit(1);
                }
            }
        }
        $stocks = [...$stocksTSE, ...$stocksTPEx, ...$stocksESM];
        $stocksMix = [...$stocksTSE, ...$stocksTPEx, ...$stocksESM, ...$stocksETF];
        $stocks_R = array_column($stocks, null, 'stock_id');
        updateIndustry($pdo, $stocksMix);
        updateSubIndustry($pdo, $stocks);
        updateConcept($pdo, $stocks);
        createJsonFile($pdo, 'stockProfileList', $stocks_R);
        createJsonFile($pdo, 'ETFProfileList', $stocksETF);
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'updateStockProfile', "基本資料及產業別及次產業概念更新完成,共耗時 {$execution_time} 秒", 'end');
    } catch (Throwable $e) {
        writeLog($pdo, 'updateStockProfile', "基本資料及產業別及次產業概念更新失敗，原因：{$e->getMessage()}", 'error');
        throw $e;
    }
}
