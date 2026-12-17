<?php
require_once("init.php");

if (
    // file_exists("data/{$targetDate}_filter.json") &&
    // file_exists("data/{$targetDate}_charts.json") &&
    file_exists("data/{$targetDate}_topPerforming.json") &&
    file_exists("data/{$targetDate}_topPerforming-charts.json")
) {
    echo '分析資料已存在';
    exit(0);
}

$SBLSoldData = getSBLSold($pdo, $targetDate);
if (isset($SBLSoldData['status']) && $SBLSoldData['status'] == 'error' || empty($SBLSoldData)) { // 未公布
    echo 'TWT93U 信用額度總量管制餘額 資料未到齊, 等待下次觸發';
    exit(0);
} else if ( // 已公布 檢查資料量 足夠 直接進行分析
    checkIfDataPublished($pdo, $targetDate, 'stock_history', 700) &&
    checkIfDataPublished($pdo, $targetDate, 'stock_insti', 700) &&
    checkIfDataPublished($pdo, $targetDate, 'stock_margin', 700) &&
    checkIfDataPublished($pdo, $targetDate, 'stock_sbl_total', 700) &&
    checkIfDataPublished($pdo, $targetDate, 'stock_sbl_sold', 700) &&
    checkIfDataPublished($pdo, $targetDate, 'TPEx_stock_history', 500) &&
    checkIfDataPublished($pdo, $targetDate, 'TPEx_stock_insti', 500) &&
    checkIfDataPublished($pdo, $targetDate, 'TPEx_stock_margin', 500) &&
    checkIfDataPublished($pdo, $targetDate, 'TPEx_stock_sbl_total', 500) &&
    checkIfDataPublished($pdo, $targetDate, 'TPEx_stock_sbl_sold', 500)
) {
    $start_time = microtime(true);
    $lineNotifyStr = '';
    $log = testRetry($pdo);
    if (!($log['log_type'] === 'generateDailyDashboard' && ($log['result'] === 'start' || $log['result'] === 'retry'))) {
        writeLog($pdo, 'generateDailyDashboard', "[{$targetDate}] 資料數量正常, 開始進行盤後篩選及評分排行", 'start');
    }

    try {
        // 篩選 排行
        $tableTWSE = ['stock_history', 'stock_insti', 'stock_margin', 'stock_sbl_total', 'stock_sbl_sold'];
        $tableTPEx = ['TPEx_stock_history', 'TPEx_stock_insti', 'TPEx_stock_margin', 'TPEx_stock_sbl_total', 'TPEx_stock_sbl_sold'];
        // $resultsTWSE = generateDailyDashboard($pdo, $targetDate, $tableTWSE);
        // $resultsTPEx = generateDailyDashboard($pdo, $targetDate, $tableTPEx);
        $resultsTopTWSE = topPerformingGenerateDailyDashboard($pdo, $targetDate, $tableTWSE);
        $resultsTopTPEx = topPerformingGenerateDailyDashboard($pdo, $targetDate, $tableTPEx);
        // $resultsMix = [...$resultsTWSE, ...$resultsTPEx];
        // createJsonFile($pdo, "{$targetDate}_filter", $resultsMix);
        // renewCharts($pdo, $targetDate, 'filter', 'charts');
        $resultsTopMix = [...$resultsTopTWSE, ...$resultsTopTPEx];
        createJsonFile($pdo, "{$targetDate}_topPerforming", $resultsTopMix);
        renewCharts($pdo, $targetDate, 'topPerforming', 'topPerforming-charts');
        // writeLog($pdo, 'generateDailyDashboard', "[{$targetDate}] 篩選分析完成，共 " . count($resultsMix) . " 檔", 'success');
        writeLog($pdo, 'topPerformingGenerateDailyDashboard', "[{$targetDate}] 排行分析完成，共 " . count($resultsTopMix) . " 檔", 'success');
        updateDateList($targetDate);
        analyzeMarketTrend($pdo);
        trackComboPerformance($pdo, $targetDate);
        callGAS([
            'date' => $targetDate,
            'action' => 'triggersSelfSelect',
            'after' => 180
        ]);
        // if (count($resultsTopMix) > 0) {
        //     $goodComboPairs = [
        //         ['籌碼潛伏', '均線上彎'],
        //         ['籌碼潛伏', '沿均線'],
        //         ['短線轉強', '均線盤整'],
        //         ['發動前夕', '均線盤整'],
        //         ['發動前夕', '均線轉弱']
        //     ];
        //     $filter = [];
        //     foreach ($resultsTopMix as $item) {
        //         $matchScore = 0;
        //         // --- 沿用的技術/籌碼面條件(4條) ---
        //         // if ($item['net_sbl'] < 0 || $item['net_sbl_sum5'] < 0) $matchScore++;                 // 借券回補
        //         // if ($item['margin_balance'] < $item['sbl_sold_balance']) $matchScore++;               // 軋空潛力
        //         if ($item['vma5'] > $item['vma20']) $matchScore++;                                    // 量能放大
        //         if ($item['bia20'] > $item['bia10'] && $item['bia10'] > $item['bia5']) $matchScore++; // 乖離率排列

        //         // --- 新增的策略/組合技條件(6條，依 comboTracking 回測結果設計) ---
        //         $comboPair = [$item['strategy_type'] ?? '', $item['ma_strategy'] ?? ''];
        //         if (in_array($comboPair, $goodComboPairs, false)) $matchScore++;                      // 策略組合命中(多組合，非單押籌碼潛伏)
        //         // if (in_array('假止跌', $item['matched_combos'] ?? [], true)) $matchScore++;            // 假止跌標籤（原名「洗盤完成」）
        //         if (in_array('法人鎖碼', $item['matched_combos'] ?? [], true)) $matchScore++;          // 法人鎖碼標籤
        //         if (!in_array($item['ma_strategy'] ?? '', ['均線偏離', '主升段加速'], true)) $matchScore++; // 不追價
        //         if (!in_array('出貨警訊', $item['matched_combos'] ?? [], true)) $matchScore++;         // 排除出貨警訊
        //         if (($item['rating'] ?? '') !== 'D') $matchScore++;                                    // 排除品質過差
        //         if ($matchScore >= 4) {
        //             $item['self_select_match_score'] = $matchScore;
        //             $filter[] = $item;
        //         }
        //     }
        //     if (count($filter) > 0) {
        //         callGAS([
        //             'date' => $targetDate,
        //             'action' => 'addSelfSelect',
        //             'data' => $filter
        //         ]);
        //     }
        // }
        if (count($resultsTopMix) > 0) {
            $filter = [];
            foreach ($resultsTopMix as $item) {
                if (
                    $item['strategy_type'] == '籌碼潛伏' &&
                    in_array('法人鎖碼', $item['matched_combos'] ?? [], true) &&
                    in_array($item['rating'], ['A', 'B', 'C'], true)
                ) {
                    $filter[] = $item;
                }
            }
            if (count($filter) > 0) {
                callGAS([
                    'date' => $targetDate,
                    'action' => 'addSelfSelect',
                    'data' => $filter
                ]);
            }
        }
        $end_time = microtime(true);
        $execution_time = round($end_time - $start_time, 2);
        writeLog($pdo, 'generateDailyDashboard', "[{$targetDate}] 盤後篩選及評分排行已完成, 共耗時 {$execution_time} 秒", 'end');

        // ETF
        $etfid = ['00981A', '00403A', '00991A'];
        foreach ($etfid as $etf_id) {
            $start_time = microtime(true);
            writeLog($pdo, "update{$etf_id}", "取得交易日期 [{$targetDate}], 開始更新 {$etf_id} 成分股資料", 'start');
            $analyzeMultiPeriodChanges = analyzeMultiPeriodChanges($pdo, $targetDate, $etf_id);
            $analysis = $analyzeMultiPeriodChanges[0];
            $lineNotifyStr .= "{$analyzeMultiPeriodChanges[1]}\n";
            createJsonFile($pdo, $targetDate . "_componentOf{$etf_id}", $analysis);
            $stockIds = [];
            $stocks = json_decode(file_get_contents("data/{$targetDate}_componentOf{$etf_id}.json"), true);
            foreach ($stocks as $v) {
                $stockIds[] = $v['stock_id'];
            }
            $result = getEtfComponentChartData($pdo,  $etf_id,  $targetDate, $stockIds);
            createJsonFile($pdo, $targetDate . "_{$etf_id}-charts", $result);
            $end_time = microtime(true);
            $execution_time = round($end_time - $start_time, 2);
            writeLog($pdo, "update{$etf_id}", "{$etf_id} 成分股資料更新完成, 共耗時 {$execution_time} 秒", 'end');
        }

        // 大盤法人買賣超
        $institutionalBuySell = getDataWithFinmind($pdo, [
            'dataset' => "TaiwanStockTotalInstitutionalInvestors",
            'start_date' => $targetDate,
            'end_date' => $targetDate,
        ])['data'];
        if (!empty($institutionalBuySell)) {
            $institutional = [];
            foreach ($institutionalBuySell as $item) {
                $institutional[$item['name']] = [
                    'buy' => round($item['buy'] / 1e8, 1),
                    'sell' => round($item['sell'] / 1e8, 1),
                    'total' => round(($item['buy'] - $item['sell']) / 1e8, 1)
                ];
            }
            $institutionalStr =
                "{$targetDate} 盤後\n" .
                "三大法人共 " . $institutional['total']['total'] . "億 (買進 " . $institutional['total']['buy'] . "億/賣出 " . $institutional['total']['sell'] . "億)\n" .
                "外資共 " . $institutional['Foreign_Investor']['total'] . "億 (買進 " . $institutional['Foreign_Investor']['buy'] . "億/賣出 " . $institutional['Foreign_Investor']['sell'] . "億)\n" .
                "投信共 " . $institutional['Investment_Trust']['total'] . "億 (買進 " . $institutional['Investment_Trust']['buy'] . "億/賣出 " . $institutional['Investment_Trust']['sell'] . "億)\n" .
                "自營商共 " . $institutional['Dealer_self']['total'] . "億 (買進 " . $institutional['Dealer_self']['buy'] . "億/賣出 " . $institutional['Dealer_self']['sell'] . "億)\n" .
                "自營商避險共 " . $institutional['Dealer_Hedging']['total'] . "億 (買進 " . $institutional['Dealer_Hedging']['buy'] . "億/賣出 " . $institutional['Dealer_Hedging']['sell'] . "億)\n\n";
            $lineNotifyStr = "{$institutionalStr}{$lineNotifyStr}";
        }

        updateSystemLog($pdo);
        lineNotification($pdo, getenv('LINE_TARGET'), "{$lineNotifyStr} 今日盤後篩選及評分排行已完成, 請稍候佈署 - https://yong-jhih.github.io/Stocks/");
    } catch (Throwable $e) {
        writeLog($pdo, 'checkAndRun', $e->getMessage(), 'error');
        updateSystemLog($pdo);
        exit(1);
    }
} else { // 已公布 資料量不足 則更新資料
    writeLog($pdo, 'updateAllHistory', "偵測 [{$targetDate}] TWT93U 信用額度總量管制餘額已公布, 準備進行更新歷史資料", 'waitting');
    updateAllHistory($pdo, $targetDate);
    updateAllTPExHistory($pdo, $targetDate);
    writeLog($pdo, 'updateAllHistory', '歷史資料更新完畢, 等待下階段進入分析', 'waitting');
    updateSystemLog($pdo);
}
