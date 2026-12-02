<?php
// 全家人記帳系統 — 對象統計報表：按年檢視各對象 1～12 月累積與全年度合計、類別明細
declare(strict_types=1);

require_once __DIR__ . '/functions.php';

// 未登入不得存取內頁
requireLogin();

$user   = currentUser();
$pdo    = getPdo();
$userId = (int) $user['id'];

$ledgerIdRaw = $_GET['ledger_id'] ?? $_GET['id'] ?? null;
$ledgerId    = filter_var($ledgerIdRaw, FILTER_VALIDATE_INT);
if ($ledgerId === false || $ledgerId === null || $ledgerId <= 0) {
    redirect('./ledgers.php?error=1');
}

// 驗證目前使用者對該帳本的存取權限（owner / member / viewer 皆可檢視報表）
$stmt = $pdo->prepare('
    SELECT l.name, l.archived, la.role
    FROM ledgers l
    INNER JOIN ledger_access la ON la.ledger_id = l.id
    WHERE l.id = :ledger_id
      AND la.user_id = :user_id
    LIMIT 1
');
$stmt->execute([':ledger_id' => $ledgerId, ':user_id' => $userId]);
$ledger = $stmt->fetch();
if ($ledger === false) {
    redirect('./ledgers.php?error=1');
}
if ((int) ($ledger['archived'] ?? 0) === 1) {
    redirect('./ledgers.php?error=1&msg=' . urlencode('此帳本已封存，無法檢視統計報表。'));
}
$accessRole = $ledger['role'];

// 查詢參數：年度、收支類型（預設支出；不含轉帳）、類別（選填）
$today       = new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei'));
$currentYear = (int) $today->format('Y');
$yearRaw     = inputString($_GET, 'year');
if (preg_match('/^\d{4}$/', $yearRaw)) {
    $year = max(1970, min(2100, (int) $yearRaw));
} else {
    $year = $currentYear;
}
$yearStr   = (string) $year;
$yearStart = $yearStr . '-01-01';
$yearEnd   = $yearStr . '-12-31';

$typeSel = inputString($_GET, 'type', 'expense');
if (!in_array($typeSel, ['expense', 'income'], true)) {
    $typeSel = 'expense';
}
$isIncome  = ($typeSel === 'income');
$typeLabel = $isIncome ? '收入' : '支出';
$amtClass  = $isIncome ? 'amt-in' : 'amt-out';
$amtSign   = $isIncome ? '+' : '-';

$catSel = inputString($_GET, 'category');

// 該帳本曾出現的類別（不含轉帳，供篩選下拉使用）
$catStmt = $pdo->prepare("
    SELECT DISTINCT category
    FROM entries
    WHERE ledger_id = :ledger_id AND deleted = 0 AND type IN ('income','expense')
    ORDER BY category
");
$catStmt->execute([':ledger_id' => $ledgerId]);
$categories = $catStmt->fetchAll(PDO::FETCH_COLUMN);

// 1. 查詢該年度每月總台幣金額（依類型與可選類別）
$baseWhere  = 'WHERE e.ledger_id = :ledger_id AND e.deleted = 0 AND e.type = :type AND e.entry_date BETWEEN :ys AND :ye';
$baseParams = [
    ':ledger_id' => $ledgerId,
    ':type'      => $typeSel,
    ':ys'        => $yearStart,
    ':ye'        => $yearEnd,
];
if ($catSel !== '') {
    $baseWhere .= ' AND e.category = :category';
    $baseParams[':category'] = $catSel;
}

$monthTotals = array_fill(1, 12, 0);
$stmt = $pdo->prepare("
    SELECT substr(e.entry_date, 6, 2) AS mm, COALESCE(SUM(e.amount_cents), 0) AS total_cents
    FROM entries e
    $baseWhere
    GROUP BY mm
");
$stmt->execute($baseParams);
while ($row = $stmt->fetch()) {
    $m = (int) $row['mm'];
    if ($m >= 1 && $m <= 12) {
        $monthTotals[$m] = (int) $row['total_cents'];
    }
}
$grandTotalCents = array_sum($monthTotals);

// 2. 查詢各對象 1～12 月分攤金額（台幣整數分）
$targetRows      = [];
$assignedByMonth = array_fill(1, 12, 0);

$stmt = $pdo->prepare("
    SELECT s.target, substr(e.entry_date, 6, 2) AS mm, COALESCE(SUM(s.amount_cents), 0) AS total_cents
    FROM entry_splits s
    INNER JOIN entries e ON e.id = s.entry_id
    $baseWhere
    GROUP BY s.target, mm
");
$stmt->execute($baseParams);
while ($row = $stmt->fetch()) {
    $target = (string) $row['target'];
    $m      = (int) $row['mm'];
    $cents  = (int) $row['total_cents'];
    if ($m < 1 || $m > 12) {
        continue;
    }
    if (!isset($targetRows[$target])) {
        $targetRows[$target] = [
            'months' => array_fill(1, 12, 0),
            'total'  => 0,
        ];
    }
    $targetRows[$target]['months'][$m] += $cents;
    $targetRows[$target]['total']      += $cents;
    $assignedByMonth[$m]               += $cents;
}

uasort($targetRows, static function (array $a, array $b): int {
    return $b['total'] <=> $a['total'];
});

$assignedTotalCents = array_sum($assignedByMonth);

$unassignedMonths = array_fill(1, 12, 0);
for ($m = 1; $m <= 12; $m++) {
    $unassignedMonths[$m] = $monthTotals[$m] - $assignedByMonth[$m];
}
$unassignedTotalCents = $grandTotalCents - $assignedTotalCents;

// 3. 當未限定單一類別時，查詢「各對象 × 類別」年度明細
$targetCategoryBreakdown = [];
if ($catSel === '' && $targetRows) {
    $stmt = $pdo->prepare("
        SELECT s.target, e.category, COALESCE(SUM(s.amount_cents), 0) AS total_cents
        FROM entry_splits s
        INNER JOIN entries e ON e.id = s.entry_id
        $baseWhere
        GROUP BY s.target, e.category
        ORDER BY total_cents DESC, e.category ASC
    ");
    $stmt->execute($baseParams);
    while ($row = $stmt->fetch()) {
        $t = (string) $row['target'];
        $targetCategoryBreakdown[$t][] = [
            'category'    => (string) $row['category'],
            'total_cents' => (int) $row['total_cents'],
        ];
    }
}

// 側欄「這本帳」成員名單
$memberStmt = $pdo->prepare('
    SELECT u.username, la.role
    FROM ledger_access la
    INNER JOIN users u ON u.id = la.user_id
    WHERE la.ledger_id = :ledger_id
    ORDER BY u.username
');
$memberStmt->execute([':ledger_id' => $ledgerId]);
$members = $memberStmt->fetchAll();

$reportBase = [
    'ledger_id' => $ledgerId,
    'year'      => $year,
    'type'      => $typeSel,
];
if ($catSel !== '') {
    $reportBase['category'] = $catSel;
}
$reportUrl = static function (array $overrides = []) use ($reportBase): string {
    $merged = array_merge($reportBase, $overrides);
    if (($merged['category'] ?? '') === '') {
        unset($merged['category']);
    }
    return './target_report.php?' . http_build_query($merged);
};
$ledgerDrillUrl = static function (int $month, string $target) use ($ledgerId, $yearStr, $typeSel, $catSel): string {
    $q = [
        'ledger_id' => $ledgerId,
        'ym'        => $yearStr . '-' . str_pad((string) $month, 2, '0', STR_PAD_LEFT),
        'type'      => $typeSel,
        'target'    => $target,
    ];
    if ($catSel !== '') {
        $q['category'] = $catSel;
    }
    return './ledger.php?' . http_build_query($q);
};
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo h($yearStr); ?> 年對象統計 - <?php echo h($ledger['name']); ?> - 全家人記帳系統</title>
    <link rel="stylesheet" href="./assets/style.css?v=20261203-1">
</head>
<body>
    <div class="app">
        <aside class="side">
            <a class="brand" href="./dashboard.php">
                <span class="brand-kicker">FAMILY VOUCHER</span>
                <b>全家人記帳系統</b>
                <span class="brand-mark" aria-hidden="true"><i class="in"></i><i class="out"></i></span>
            </a>
            <nav class="nav" aria-label="主要導覽">
                <p class="nav-h">帳務</p>
                <a class="nav-item" href="./dashboard.php">儀表板</a>
                <a class="nav-item active" href="./ledgers.php">帳本列表</a>
                <a class="nav-item" href="./add_entry.php?ledger_id=<?php echo h((string) $ledgerId); ?>">新增記錄</a>
                <a class="nav-item" href="./calendar.php">行事曆檢視</a>
                <a class="nav-item" href="./search.php">全站搜尋</a>
                <a class="nav-item" href="./change_password.php">變更密碼</a>
                <?php if ($user['role'] === 'admin'): ?>
                    <p class="nav-h">後台</p>
                    <a class="nav-item" href="./admin/users.php">使用者管理</a>
                    <a class="nav-item" href="./admin/ledgers.php">帳本管理</a>
                    <a class="nav-item" href="./admin/audit_log.php">操作紀錄</a>
                <?php endif; ?>
            </nav>
            <div class="rail">
                <p class="nav-h">這本帳 No.<?php echo h(str_pad((string) $ledgerId, 3, '0', STR_PAD_LEFT)); ?></p>
                <div class="rail-name"><?php echo h($ledger['name']); ?></div>
                <ul class="rail-members">
                    <?php foreach ($members as $m): ?>
                        <li><span class="rail-user"><?php echo h($m['username']); ?></span><span class="role-chip small"><?php echo h($m['role']); ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <div class="side-foot">
                <div class="who"><b><?php echo h($user['username']); ?></b><span class="role-chip"><?php echo h($user['role']); ?></span></div>
                <button type="button" class="font-size-toggle" id="fontSizeToggle" title="切換大字模式">大字 A</button>
                <a class="logout" href="./logout.php">登出</a>
            </div>
        </aside>

        <div class="main">
            <main class="sheet">
                <div class="page-head">
                    <div>
                        <h1>對象統計（月／年累積）</h1>
                        <p class="sub">帳本：<strong><?php echo h($ledger['name']); ?></strong>　·　<a href="./ledger.php?ledger_id=<?php echo h((string) $ledgerId); ?>">← 返回帳本詳情</a></p>
                    </div>
                    <?php if (in_array($accessRole, ['owner', 'member'], true)): ?>
                        <a href="./add_entry.php?ledger_id=<?php echo h((string) $ledgerId); ?>" class="btn primary">＋ 新增記錄</a>
                    <?php endif; ?>
                </div>

                <nav class="month-bar" aria-label="年度切換">
                    <a class="btn secondary sm" href="<?php echo h($reportUrl(['year' => $year - 1])); ?>">← <?php echo h((string) ($year - 1)); ?> 年</a>
                    <div class="month-bar-cur">
                        <strong><?php echo h($yearStr); ?> 年<?php echo $catSel !== '' ? ' · ' . h($catSel) : ''; ?></strong>
                        <?php if ($year !== $currentYear): ?>
                            <a class="month-today" href="<?php echo h($reportUrl(['year' => $currentYear])); ?>">回今年</a>
                        <?php endif; ?>
                    </div>
                    <a class="btn secondary sm" href="<?php echo h($reportUrl(['year' => $year + 1])); ?>"><?php echo h((string) ($year + 1)); ?> 年 →</a>
                </nav>

                <form method="GET" action="./target_report.php" class="filters report-filters" aria-label="報表篩選">
                    <input type="hidden" name="ledger_id" value="<?php echo h((string) $ledgerId); ?>">
                    <input type="hidden" name="year" value="<?php echo h($yearStr); ?>">
                    <label class="filter">
                        <span class="filter-label">統計類型</span>
                        <select name="type" class="select filter-input">
                            <option value="expense"<?php echo $typeSel === 'expense' ? ' selected' : ''; ?>>支出（藍）</option>
                            <option value="income"<?php echo $typeSel === 'income' ? ' selected' : ''; ?>>收入（紅）</option>
                        </select>
                    </label>
                    <label class="filter">
                        <span class="filter-label">類別範圍</span>
                        <select name="category" class="select filter-input">
                            <option value="">全部類別</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo h($cat); ?>"<?php echo $cat === $catSel ? ' selected' : ''; ?>><?php echo h($cat); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" class="btn primary sm">查看統計</button>
                    <?php if ($catSel !== ''): ?>
                        <a class="btn secondary sm" href="<?php echo h($reportUrl(['category' => ''])); ?>">看全部類別</a>
                    <?php endif; ?>
                </form>

                <div class="plates">
                    <div class="plate <?php echo $isIncome ? 'in' : 'out'; ?>">
                        <small><?php echo h($yearStr); ?> 年<?php echo h($typeLabel); ?>總額<?php echo $catSel !== '' ? '（' . h($catSel) . '）' : ''; ?></small>
                        <div class="v"><?php echo h($amtSign) . h(formatCents($grandTotalCents)); ?></div>
                    </div>
                    <div class="plate">
                        <small>已指定對象合計（<?php echo h(formatPercentTenths($assignedTotalCents, $grandTotalCents)); ?>）</small>
                        <div class="v <?php echo $amtClass; ?>"><?php echo h($amtSign) . h(formatCents($assignedTotalCents)); ?></div>
                    </div>
                    <div class="plate">
                        <small>未指定對象金額（<?php echo h(formatPercentTenths($unassignedTotalCents, $grandTotalCents)); ?>）</small>
                        <div class="v"><?php echo h($unassignedTotalCents >= 0 ? $amtSign : '') . h(formatCents($unassignedTotalCents)); ?></div>
                    </div>
                </div>

                <h3>各對象 1～12 月累積表（台幣）<span class="h3-meta">共 <?php echo h((string) count($targetRows)); ?> 位對象 · 點金額可查看該月分錄</span></h3>

                <?php if ($grandTotalCents === 0): ?>
                    <p class="empty"><?php echo h($yearStr); ?> 年尚無符合條件的<?php echo h($typeLabel); ?>記錄。</p>
                <?php else: ?>
                    <?php if (!$targetRows): ?>
                        <p class="alert success" role="status">本年度尚無設定「對象分攤」的記錄。您可以在新增或編輯記錄時設定對象分攤，或在帳本詳情點每筆記錄旁的「分攤」補填。</p>
                    <?php endif; ?>

                    <div class="table-wrap report-table-wrap">
                        <table class="table report-table">
                            <thead>
                                <tr>
                                    <th class="sticky-col">對象</th>
                                    <?php for ($m = 1; $m <= 12; $m++): ?>
                                        <th class="num"><?php echo h((string) $m); ?>月</th>
                                    <?php endfor; ?>
                                    <th class="num report-total-col">年度合計</th>
                                    <th class="num">占比</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($targetRows as $targetName => $data): ?>
                                    <tr>
                                        <th scope="row" class="sticky-col report-target-cell"><?php echo h($targetName); ?></th>
                                        <?php for ($m = 1; $m <= 12; $m++): ?>
                                            <?php $mc = $data['months'][$m]; ?>
                                            <td class="num">
                                                <?php if ($mc > 0): ?>
                                                    <a class="report-cell-link <?php echo $amtClass; ?>" href="<?php echo h($ledgerDrillUrl($m, $targetName)); ?>"><?php echo h(formatCents($mc)); ?></a>
                                                <?php else: ?>
                                                    <span class="report-zero">—</span>
                                                <?php endif; ?>
                                            </td>
                                        <?php endfor; ?>
                                        <td class="num report-total-col <?php echo $amtClass; ?>"><?php echo h(formatCents($data['total'])); ?></td>
                                        <td class="num"><?php echo h(formatPercentTenths($data['total'], $grandTotalCents)); ?></td>
                                    </tr>
                                <?php endforeach; ?>

                                <?php if ($unassignedTotalCents !== 0): ?>
                                    <tr class="report-unassigned-row">
                                        <th scope="row" class="sticky-col report-target-cell">未指定對象</th>
                                        <?php for ($m = 1; $m <= 12; $m++): ?>
                                            <?php $uc = $unassignedMonths[$m]; ?>
                                            <td class="num">
                                                <?php if ($uc !== 0): ?>
                                                    <a class="report-cell-link" href="<?php echo h($ledgerDrillUrl($m, '__none__')); ?>"><?php echo h(formatCents($uc)); ?></a>
                                                <?php else: ?>
                                                    <span class="report-zero">—</span>
                                                <?php endif; ?>
                                            </td>
                                        <?php endfor; ?>
                                        <td class="num report-total-col"><?php echo h(formatCents($unassignedTotalCents)); ?></td>
                                        <td class="num"><?php echo h(formatPercentTenths($unassignedTotalCents, $grandTotalCents)); ?></td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                            <tfoot>
                                <tr class="report-foot-row">
                                    <th scope="row" class="sticky-col">年度合計</th>
                                    <?php for ($m = 1; $m <= 12; $m++): ?>
                                        <td class="num">
                                            <?php if ($monthTotals[$m] > 0): ?>
                                                <?php echo h(formatCents($monthTotals[$m])); ?>
                                            <?php else: ?>
                                                <span class="report-zero">—</span>
                                            <?php endif; ?>
                                        </td>
                                    <?php endfor; ?>
                                    <td class="num report-total-col <?php echo $amtClass; ?>"><?php echo h(formatCents($grandTotalCents)); ?></td>
                                    <td class="num">100.0%</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    <div class="report-cards" aria-label="各對象年度統計清單">
                        <?php foreach ($targetRows as $targetName => $data): ?>
                            <?php
                                $activeMonths = 0;
                                foreach ($data['months'] as $mc) {
                                    if ($mc > 0) $activeMonths++;
                                }
                            ?>
                            <article class="report-card <?php echo $isIncome ? 'in' : 'out'; ?>">
                                <div class="report-card-head">
                                    <div>
                                        <strong class="report-card-name"><?php echo h($targetName); ?></strong>
                                        <span class="role-tag"><?php echo h(formatPercentTenths($data['total'], $grandTotalCents)); ?></span>
                                    </div>
                                    <div class="report-card-total mono <?php echo $amtClass; ?>"><?php echo h($amtSign) . h(formatCents($data['total'])); ?></div>
                                </div>
                                <details class="report-months-box">
                                    <summary class="report-months-toggle">查看 1～12 月明細（<?php echo h((string) $activeMonths); ?> 個月有記錄）</summary>
                                    <div class="report-months-grid">
                                        <?php for ($m = 1; $m <= 12; $m++): ?>
                                            <?php $mc = $data['months'][$m]; ?>
                                            <div class="report-month-item<?php echo $mc > 0 ? ' has-val' : ''; ?>">
                                                <small><?php echo h((string) $m); ?> 月</small>
                                                <?php if ($mc > 0): ?>
                                                    <a class="mono <?php echo $amtClass; ?>" href="<?php echo h($ledgerDrillUrl($m, $targetName)); ?>"><?php echo h(formatCents($mc)); ?></a>
                                                <?php else: ?>
                                                    <span class="mono report-zero">—</span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endfor; ?>
                                    </div>
                                </details>
                            </article>
                        <?php endforeach; ?>

                        <?php if ($unassignedTotalCents !== 0): ?>
                            <article class="report-card unassigned">
                                <div class="report-card-head">
                                    <div>
                                        <strong class="report-card-name">未指定對象</strong>
                                        <span class="role-tag"><?php echo h(formatPercentTenths($unassignedTotalCents, $grandTotalCents)); ?></span>
                                    </div>
                                    <div class="report-card-total mono"><?php echo h(formatCents($unassignedTotalCents)); ?></div>
                                </div>
                                <details class="report-months-box">
                                    <summary class="report-months-toggle">查看各月未分攤金額（可點進補分攤）</summary>
                                    <div class="report-months-grid">
                                        <?php for ($m = 1; $m <= 12; $m++): ?>
                                            <?php $uc = $unassignedMonths[$m]; ?>
                                            <div class="report-month-item<?php echo $uc !== 0 ? ' has-val' : ''; ?>">
                                                <small><?php echo h((string) $m); ?> 月</small>
                                                <?php if ($uc !== 0): ?>
                                                    <a class="mono" href="<?php echo h($ledgerDrillUrl($m, '__none__')); ?>"><?php echo h(formatCents($uc)); ?></a>
                                                <?php else: ?>
                                                    <span class="mono report-zero">—</span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endfor; ?>
                                    </div>
                                </details>
                            </article>
                        <?php endif; ?>
                    </div>

                    <?php if ($catSel === '' && $targetCategoryBreakdown): ?>
                        <hr class="tear">
                        <h3>各對象類別明細（<?php echo h($yearStr); ?> 年）<span class="h3-meta">點類別可單獨查看該類別的對象排行</span></h3>
                        <div class="breakdown-grid">
                            <?php foreach ($targetRows as $targetName => $data): ?>
                                <?php $cats = $targetCategoryBreakdown[$targetName] ?? []; ?>
                                <?php if (!$cats) continue; ?>
                                <section class="breakdown-card">
                                    <div class="breakdown-head">
                                        <strong><?php echo h($targetName); ?></strong>
                                        <span class="mono <?php echo $amtClass; ?>"><?php echo h(formatCents($data['total'])); ?></span>
                                    </div>
                                    <ul class="breakdown-list">
                                        <?php foreach ($cats as $item): ?>
                                            <li>
                                                <a href="<?php echo h($reportUrl(['category' => $item['category']])); ?>"><?php echo h($item['category']); ?></a>
                                                <span class="breakdown-val">
                                                    <b class="mono"><?php echo h(formatCents($item['total_cents'])); ?></b>
                                                    <small class="mono meta"><?php echo h(formatPercentTenths($item['total_cents'], $data['total'])); ?></small>
                                                </span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </section>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </main>
        </div>
    </div>
    <script src="./assets/app.js?v=31"></script>
</body>
</html>
