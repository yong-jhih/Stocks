<?php
require_once("init.php");

// if (
//     file_exists("data/{$targetDate}_self-select.json") &&
//     file_exists("data/{$targetDate}_self-charts.json")
// ) {
//     echo '分析資料已存在';
//     exit(0);
// }

$stockJson = getenv('STOCK_DATA');
$stocks = json_decode($stockJson, true);
$stockList = [];
foreach ($stocks as $stock) {
    $stockList[] = $stock['code'];
}
if (count($stockList) == 0) {
    echo '自選清單為空, 退出分析';
    exit(0);
}

if (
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
    echo '資料數量正常, 開始進行自選分析';
    try {
        $tableTWSE = ['stock_history', 'stock_insti', 'stock_margin', 'stock_sbl_total', 'stock_sbl_sold'];
        $tableTPEx = ['TPEx_stock_history', 'TPEx_stock_insti', 'TPEx_stock_margin', 'TPEx_stock_sbl_total', 'TPEx_stock_sbl_sold'];
        $resultsTWSE = selfSelectGenerateDailyDashboard($pdo, $targetDate, $tableTWSE, $stockList);
        $resultsTPEx = selfSelectGenerateDailyDashboard($pdo, $targetDate, $tableTPEx, $stockList);
        $resultsMix = [...$resultsTWSE, ...$resultsTPEx];
        if (createJsonFile($pdo, "{$targetDate}_self-select", $resultsMix, 'data', false) === null) {
            throw new Exception("自選分析檔案寫入失敗: data/{$targetDate}_self-select.json");
        }
        renewCharts($pdo, $targetDate, 'self-select', 'self-charts');
        callGAS([
            'date' => $targetDate,
            'action' => 'upload',
            'after' => 600
        ]);
        cleanData(20);
        updateSystemLog($pdo);
    } catch (Throwable $e) {
        echo 'selfSelect:' . $e->getMessage();
        exit(1);
    }
} else {
    echo '資料數量不足, 請檢查資料更新狀態';
    exit(1);
}
