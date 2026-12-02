<?php
// 全家人記帳系統 — 共用輔助函數

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

/**
 * 將字串安全地輸出為 HTML（XSS 防護）。頁面上所有輸出皆經本函數。
 */
function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * 安全取得字串輸入參數。
 *
 * 從 $_GET / $_POST 等來源陣列讀取指定鍵值；值不存在或非字串時回傳 $default，
 * 否則回傳去除首尾空白後的字串。query string 的 entry_date[]=x 會被 PHP 解析
 * 成陣列，若直接流入字串型別參數（isValidDate()、trim()、toCents()、h() 等）
 * 會造成 TypeError（HTTP 500），本函數統一在讀取端防禦。
 *
 * @param array $src 來源陣列（$_GET 或 $_POST）
 * @param string $key 參數名稱
 * @param string $default 值不存在或非字串時回傳的預設值
 * @return string 去除首尾空白後的字串
 */
function inputString(array $src, string $key, string $default = ''): string
{
    if (!isset($src[$key]) || !is_string($src[$key])) {
        return $default;
    }
    return trim($src[$key]);
}

/**
 * 導向相對網址（./ 開頭），讓應用程式可部署於任意子目錄。
 * 呼叫後務必 exit()。
 */
function redirect(string $url): void
{
    if (str_starts_with($url, '/')) {
        $url = '.' . $url;
    }
    if (!str_starts_with($url, './') && !str_starts_with($url, '../')) {
        $url = './' . $url;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $queryString = parse_url($url, PHP_URL_QUERY);
        if (is_string($queryString)) {
            parse_str($queryString, $query);
            if (isset($query['msg']) && is_string($query['msg'])) {
                $url .= '&msg_sig=' . noticeSignature($query['msg']);
            }
        }
    }
    header('Location: ' . $url, true, 302);
    exit;
}

/**
 * 依實際入口目錄產生根目錄頁面的相對路徑。
 */
function appRootPath(string $page): string
{
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? '';
    if (!is_string($scriptFilename) || $scriptFilename === '') {
        return './' . $page;
    }

    $scriptDir = realpath(dirname($scriptFilename));
    $adminDir = realpath(__DIR__ . '/admin');
    if ($scriptDir === false || $adminDir === false) {
        return './' . $page;
    }

    if ($scriptDir === $adminDir || str_starts_with($scriptDir, $adminDir . DIRECTORY_SEPARATOR)) {
        return '../' . $page;
    }
    return './' . $page;
}

/**
 * 要求已登入；未登入則導向登入頁。
 */
function requireLogin(): void
{
    if (empty($_SESSION['user_id'])) {
        redirect(appRootPath('login.php'));
    }
    requireSessionFresh();
}

/**
 * 檢查 Session 是否仍新鮮（FIND-013、FIND-016）。
 *
 * 若使用者的密碼在 Session 建立之後已被變更（password_changed_at > authed_at），
 * 則使既有 Session 失效並導向登入頁，防止已竊取的 Session 在密碼重設後仍可存取系統。
 *
 * 若 Session 對應的使用者已不存在（帳號遭刪除），同樣銷毀 Session 並導向登入頁。
 *
 * 若 Session 超過閒置閾值（預設 30 分鐘）未有任何活動，也會導向登入頁，
 * 避免共享電腦上遺留的已登入 Session 被他人濫用。
 *
 * 每次呼叫都會以 users.role 刷新 $_SESSION['role']，確保 requireAdmin()
 * 使用資料庫中的最新角色（管理員被降級後舊 Session 立即失去後台權限）。
 */
function requireSessionFresh(): void
{
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return;
    }
    $authedAt = (int) ($_SESSION['authed_at'] ?? 0);
    if ($authedAt <= 0) {
        return;
    }

    // FIND-016：閒置過期檢查（30 分鐘）
    $idleTimeout = 1800; // 秒
    $lastActivity = (int) ($_SESSION['last_activity'] ?? $authedAt);
    if (time() - $lastActivity > $idleTimeout) {
        $_SESSION = [];
        if (isset($_COOKIE[session_name()])) {
            setcookie(session_name(), '', time() - 42000, '/');
        }
        session_destroy();
        redirect(appRootPath('login.php'));
    }
    // 更新最後活動時間
    $_SESSION['last_activity'] = time();

    $pdo = getPdo();
    $stmt = $pdo->prepare('SELECT password_changed_at, role FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $userId]);
    $row = $stmt->fetch();
    if ($row === false) {
        // 使用者已不存在（帳號遭刪除），銷毀 Session（與閒置逾時分支相同處理）
        $_SESSION = [];
        if (isset($_COOKIE[session_name()])) {
            setcookie(session_name(), '', time() - 42000, '/');
        }
        session_destroy();
        redirect(appRootPath('login.php'));
    }
    // 以資料庫角色刷新 Session 角色，讓 requireAdmin() 依最新權限判斷
    $_SESSION['role'] = (string) ($row['role'] ?? '');
    $passwordChangedAt = (string) ($row['password_changed_at'] ?? '');
    if ($passwordChangedAt === '') {
        return; // 從未變更過密碼，不強制失效
    }
    $changedAt = strtotime($passwordChangedAt);
    if ($changedAt !== false && $authedAt < $changedAt) {
        // 密碼在 Session 建立後已變更，銷毀既有 Session
        $_SESSION = [];
        if (isset($_COOKIE[session_name()])) {
            setcookie(session_name(), '', time() - 42000, '/');
        }
        session_destroy();
        redirect(appRootPath('login.php'));
    }
}

/**
 * 回傳目前登入使用者；未登入回傳 null。
 */
function currentUser(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    return [
        'id'       => (int) $_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'role'     => $_SESSION['role'],
    ];
}

/**
 * 要求管理員權限；非管理員導回登入頁。
 */
function requireAdmin(): void
{
    requireLogin();
    if ((string) ($_SESSION['role'] ?? '') !== 'admin') {
        redirect(appRootPath('login.php'));
    }
}

/**
 * 取得表單 CSRF 欄位值。
 * 若 Session 中尚未產生 token（如首次 GET 登入頁），則立即產生並儲存，
 * 確保後續 POST 的 checkCsrf() 能以同一個 token 驗證。
 */
function csrfToken(): string
{
    $token = (string) ($_SESSION['csrf_token'] ?? '');
    if ($token === '') {
        $token = bin2hex(random_bytes(32));
        $_SESSION['csrf_token'] = $token;
    }
    return $token;
}

/**
 * 驗證 CSRF 欄位（constant-time 比較）。
 */
function checkCsrf(string $token): bool
{
    if ($token === '' || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * 以目前 Session 的 CSRF Token 簽署 redirect 提示文字。
 */
function noticeSignature(string $msg): string
{
    return hash_hmac('sha256', $msg, csrfToken());
}

/**
 * 僅接受由 redirect() 簽署的提示文字，避免透過網址偽造通知。
 */
function signedNotice(): string
{
    $signature = inputString($_GET, 'msg_sig');
    if ($signature === '') {
        return '';
    }
    $msg = inputString($_GET, 'msg');
    return hash_equals(noticeSignature($msg), $signature) ? $msg : '';
}

/**
 * 將整數分金額格式化為顯示用字串（不使用 FLOAT）。
 * 例如 12345 -> '123.45'，-500 -> '-5.00'。
 */
function formatCents(int $cents): string
{
    $negative = $cents < 0;
    $abs      = abs($cents);
    $dollars  = intdiv($abs, 100);
    $centsPart = $abs % 100;
    // 千分位：長輩辨識大面額金額（純顯示，解析不受影響）
    return ($negative ? '-' : '') . number_format($dollars) . '.' . str_pad((string) $centsPart, 2, '0', STR_PAD_LEFT);
}

/**
 * 將整數分金額格式化為無千分位的輸入框用字串（不使用 FLOAT）。
 * 例如 123456 -> '1234.56'，500 -> '5.00'。
 * 僅供表單 input value 回填，確保使用者可將預填值原樣提交，
 * 且被 parseAmountCents()/toCents() 接受；顯示用請仍用 formatCents()。
 */
function formatCentsPlain(int $cents): string
{
    $negative = $cents < 0;
    $abs      = abs($cents);
    $dollars  = intdiv($abs, 100);
    $centsPart = $abs % 100;
    return ($negative ? '-' : '') . (string) $dollars . '.' . str_pad((string) $centsPart, 2, '0', STR_PAD_LEFT);
}

/**
 * 將金額字串解析為整數分（不使用 FLOAT）。
 * 接受 '100' 或 '100.50'（至多小數點後兩位），否則回傳 false。
 * @deprecated 自 v2026-11 起改用 parseAmountCents()，保留此函數以維持向後相容。
 */
function toCents(string $amount): int|false
{
    return parseAmountCents($amount);
}

/**
 * 通用金額字串解析為整數分（不使用 FLOAT）。
 * 接受 '100' 或 '100.50'（至多小數點後兩位），否則回傳 false。
 * @param string $amount 金額字串（如 '100'、'100.50'）
 * @param int $maxIntDigits 整數部最大位數（預設 10，JPY 等無小數幣別亦適用）
 * @return int|false 解析成功回傳整數分，失敗回傳 false
 * 【後端必驗】add_entry.php、edit_entry.php 必須呼叫此函數驗證原幣金額
 */
function parseAmountCents(string $amount, int $maxIntDigits = 10): int|false
{
    $amount = trim($amount);
    if ($amount === '' || !preg_match('/^(\d{1,' . $maxIntDigits . '})(?:\.(\d{1,2}))?$/', $amount, $m)) {
        return false;
    }
    $dollars = (int) $m[1];
    $cents   = isset($m[2]) ? (int) str_pad($m[2], 2, '0', STR_PAD_RIGHT) : 0;
    return $dollars * 100 + $cents;
}

/**
 * 支援幣別白名單（本期最小支援集：TWD/USD/JPY/CNY，易擴充）
 */
function getSupportedCurrencies(): array
{
    return ['TWD', 'USD', 'JPY', 'CNY', 'EUR', 'HKD', 'KRW', 'GBP', 'AUD', 'CAD', 'SGD', 'THB', 'VND', 'IDR', 'MYR', 'PHP'];
}

/**
 * 驗證幣別是否支援【後端必驗】
 */
function isSupportedCurrency(string $currency): bool
{
    return in_array(strtoupper($currency), getSupportedCurrencies(), true);
}

/**
 * 依匯率將原幣整數分換算為台幣整數分（四捨五入到分，純整數運算）
 * @param int $foreignCents 原幣金額（整數分）
 * @param int $rateBasisPoints 匯率 basis points（萬分位），10000 = 1.0000
 * @return int 台幣整數分
 * @throws ValueError 換算結果超出 PHP 整數範圍
 * 【後端必驗】add_entry.php、edit_entry.php 必須呼叫此函數計算 amount_cents
 */
function convertToTwdCents(int $foreignCents, int $rateBasisPoints): int
{
    // 台幣整數分 = round(foreignCents * rateBasisPoints / 10000)
    // 使用整數四捨五入：(foreignCents * rateBasisPoints + 5000) / 10000
    // 先檢查乘法是否溢位
    $product = $foreignCents * $rateBasisPoints;
    if ($product > PHP_INT_MAX || $product < -PHP_INT_MAX) {
        throw new ValueError('換算結果超出整數範圍：foreignCents=' . $foreignCents . ' rateBasisPoints=' . $rateBasisPoints);
    }
    // 整數除法（intdiv）：與 (int)(($product + 5000) / 10000) 同為向零取整，
    // 但不經過 FLOAT，避免大數失去精度
    return intdiv($product + 5000, 10000); // 四捨五入（+5000 相當於 /10000 後的 0.5）
}

/**
 * 匯率 basis points 驗證【後端必驗】
 * @param int $rateBasisPoints 萬分位匯率（1 ~ 100,000,000 對應 0.0001 ~ 10000.0000）
 * @return bool
 */
function isValidExchangeRateBasisPoints(int $rateBasisPoints): bool
{
    return $rateBasisPoints >= 1 && $rateBasisPoints <= 100000000;
}

/**
 * 解析匯率字串為 basis points（萬分位），接受小數點後 1–4 位（不使用 FLOAT）。
 * 例如 "32.5000" → 325000，"32.5" → 325000，"1.0000" → 10000。
 * @param string $rate 匯率字串
 * @return int|false basis points，失敗回傳 false
 * 【後端必驗】add_entry.php、edit_entry.php 必須呼叫此函數驗證匯率
 */
function parseExchangeRateBasisPoints(string $rate): int|false
{
    $rate = trim($rate);
    if ($rate === '' || !preg_match('/^(\d{1,10})(?:\.(\d{1,4}))?$/', $rate, $m)) {
        return false;
    }
    $intPart = (int) $m[1];
    $fracPart = isset($m[2]) ? str_pad((string) $m[2], 4, '0', STR_PAD_RIGHT) : '0000';
    $basisPoints = $intPart * 10000 + (int) $fracPart;
    return $basisPoints;
}

/**
 * 格式化原幣金額顯示（依幣別決定小數位）
 * @param int $foreignCents 原幣金額（整數分）
 * @param string $currency 幣別代碼
 * @return string 格式化後字串，**輸出時必須經 h() 轉義**
 */
function formatForeignAmount(int $foreignCents, string $currency): string
{
    $zeroDecimal = ['JPY', 'KRW', 'VND', 'IDR', 'CLP', 'PYG'];
    $currency = strtoupper($currency);
    $negative = $foreignCents < 0;
    $abs = abs($foreignCents);
    
    if (in_array($currency, $zeroDecimal, true)) {
        return ($negative ? '-' : '') . number_format(intdiv($abs, 100));
    }
    $dollars = intdiv($abs, 100);
    $centsPart = $abs % 100;
    return ($negative ? '-' : '') . number_format($dollars) . '.' . str_pad((string) $centsPart, 2, '0', STR_PAD_LEFT);
}

/**
 * 台幣列舊資料把 original_amount_cents 存成 0。顯示與匯出時改用台幣金額，避免畫面上出現 0.00。
 */
function displayOriginalCents(int $originalCents, int $amountCents, string $currency): int
{
    if (strtoupper($currency) === 'TWD' && $originalCents === 0) {
        return $amountCents;
    }
    return $originalCents;
}

/**
 * 將 basis points 匯率格式化顯示（如 325000 → "32.5000"）
 * @param int $rateBasisPoints
 * @return string **輸出時必須經 h() 轉義**
 */
function formatExchangeRate(int $rateBasisPoints): string
{
    $intPart = intdiv($rateBasisPoints, 10000);
    $fracPart = $rateBasisPoints % 10000;
    return $intPart . '.' . str_pad((string) $fracPart, 4, '0', STR_PAD_LEFT);
}

/**
 * 驗證字串是否為合法的 Y-m-d 曆日。
 */
function isValidDate(string $date): bool
{
    $dt = DateTime::createFromFormat('Y-m-d', $date);
    return $dt !== false && $dt->format('Y-m-d') === $date;
}

/**
 * 依起始日期的日數計算下一個每月預計日期，並將月底收斂至該月最後一天。
 */
function nextMonthlyDueDate(string $startDate, string $currentDue, string $today): string
{
    $anchorDay = (int) substr($startDate, 8, 2);
    $year = (int) substr($currentDue, 0, 4);
    $month = (int) substr($currentDue, 5, 2);

    do {
        if ($month === 12) {
            $year++;
            $month = 1;
        } else {
            $month++;
        }
        $monthStart = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $day = min($anchorDay, (int) $monthStart->format('t'));
        $next = $monthStart->format('Y-m') . '-' . str_pad((string) $day, 2, '0', STR_PAD_LEFT);
    } while ($next <= $today);

    return $next;
}

/**
 * 驗證密碼強度（FIND-018）。
 *
 * 規則：
 * - 長度至少 10 字元
 * - 至少包含大寫、小寫、數字、符號中的三種類別
 *
 * 回傳 ['ok' => bool, 'reason' => string]，ok 為 true 時 reason 為空字串。
 */
function validatePasswordStrength(string $password): array
{
    if (strlen($password) < 10) {
        return ['ok' => false, 'reason' => '新密碼至少需要 10 個字元。'];
    }
    $hasUpper   = (bool) preg_match('/[A-Z]/', $password);
    $hasLower   = (bool) preg_match('/[a-z]/', $password);
    $hasDigit   = (bool) preg_match('/[0-9]/', $password);
    $hasSymbol  = (bool) preg_match('/[^A-Za-z0-9]/', $password);
    $categoryCount = $hasUpper + $hasLower + $hasDigit + $hasSymbol;
    if ($categoryCount < 3) {
        return ['ok' => false, 'reason' => '新密碼需同時包含大寫、小寫、數字、符號中的至少三種類別。'];
    }
    return ['ok' => true, 'reason' => ''];
}

/**
 * 判斷密碼是否為不得使用的預設佔位符值。
 *
 * 複製 .env.example 未替換 ADMIN_PASSWORD 時，不得允許以該佔位符登入，
 * 也不可將其種子寫入 users 表。此函數為單一來源，由 login.php 與
 * seedAdmin() 共同呼叫，避免名單重複定義。
 *
 * @param string $password 欲檢查的明文密碼
 * @return bool 是否為禁止的佔位符密碼
 */
function isPlaceholderPassword(string $password): bool
{
    $placeholders = [
        'YOUR_STRONG_PASSWORD_HERE',
        'admin',
        'password',
        '',
    ];
    return in_array($password, $placeholders, true);
}

/**
 * 判斷指定識別碼（帳號|IP）是否處於登入鎖定期間。
 *
 * locked_until 設定且未過期時回傳 true，否則回傳 false。
 */
function isLoginLocked(string $identifier): bool
{
    $pdo = getPdo();
    $stmt = $pdo->prepare(
        'SELECT locked_until FROM login_attempts WHERE identifier = :identifier'
    );
    $stmt->execute([':identifier' => $identifier]);
    $row = $stmt->fetch();
    if ($row === false || $row['locked_until'] === null || $row['locked_until'] === '') {
        return false;
    }
    return (string) $row['locked_until'] > (new DateTime('now'))->format('Y-m-d H:i:s');
}

/**
 * 記錄一次登入失敗。
 *
 * failed_count 遞增；累計達 5 次時，將 locked_until 設為 15 分鐘後，鎖定該識別碼。
 * 全部採用預備陳述式，不拼字串 SQL。
 */
function recordLoginFailure(string $identifier): void
{
    $pdo = getPdo();
    $now = (new DateTime('now'))->format('Y-m-d H:i:s');

    $stmt = $pdo->prepare(<<<'SQL'
    INSERT INTO login_attempts (identifier, failed_count, updated_at)
    VALUES (:identifier, 1, :updated_at)
    ON CONFLICT(identifier) DO UPDATE SET
        failed_count = failed_count + 1,
        updated_at   = :updated_at
    SQL);
    $stmt->execute([
        ':identifier' => $identifier,
        ':updated_at' => $now,
    ]);

    $stmt = $pdo->prepare(
        'SELECT failed_count FROM login_attempts WHERE identifier = :identifier'
    );
    $stmt->execute([':identifier' => $identifier]);
    $row = $stmt->fetch();
    if ($row !== false && (int) $row['failed_count'] >= 5) {
        $lockedUntil = (new DateTime('now'))->modify('+15 minutes')->format('Y-m-d H:i:s');
        $stmt = $pdo->prepare(
            'UPDATE login_attempts
             SET locked_until = :locked_until, updated_at = :updated_at
             WHERE identifier = :identifier'
        );
        $stmt->execute([
            ':locked_until' => $lockedUntil,
            ':updated_at'   => $now,
            ':identifier'   => $identifier,
        ]);
    }
}

/**
 * 寫入錯誤日誌（private_data/error.log）。
 * 用於需要明確記錄的錯誤點；PHP 層級的 errors/warnings 由 config.php 的
 * ini_set('error_log', ...) 自動導向同一個檔案。
 */
function logError(string $message): void
{
    error_log('[' . (new DateTime('now'))->format('Y-m-d H:i:s') . '] ' . $message);
}

/**
 * 寫入操作審計紀錄（audit_log 表）。
 *
 * - $userId / $username 未指定時，自動從目前 session 取得（未登入則記 NULL / 空字串）
 * - 僅供追蹤「誰做了什麼」，不記錄密碼、金鑰等機敏內容
 * - 任何失敗都不得影響主流程：失敗時改寫 error.log 並繼續執行
 */
function logAudit(string $action, string $detail = '', ?int $userId = null, ?string $username = null): void
{
    try {
        if ($userId === null && !empty($_SESSION['user_id'])) {
            $userId = (int) $_SESSION['user_id'];
        }
        if ($username === null) {
            $username = (string) ($_SESSION['username'] ?? '');
        }
        // 截斷使用者可控的欄位，避免異常輸入灌爆 audit_log
        $truncate = static fn(string $s, int $max): string => function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max);
        $username = $truncate($username, 64);
        $detail   = $truncate($detail, 255);

        $pdo  = getPdo();
        $stmt = $pdo->prepare(
            'INSERT INTO audit_log (user_id, username, action, detail, ip)
             VALUES (:user_id, :username, :action, :detail, :ip)'
        );
        $stmt->execute([
            ':user_id'  => $userId,
            ':username' => $username,
            ':action'   => $action,
            ':detail'   => $detail,
            ':ip'       => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        ]);
    } catch (Throwable $e) {
        // 審計失敗不可中斷主流程，改寫 error.log 即可
        logError('audit log failed (action=' . $action . '): ' . $e->getMessage());
    }
}

/**
 * 登入成功後清除指定識別碼的失敗紀錄與鎖定狀態。
 */
function clearLoginAttempts(string $identifier): void
{
    $pdo = getPdo();
    $stmt = $pdo->prepare(<<<'SQL'
    INSERT INTO login_attempts (identifier, failed_count, locked_until, updated_at)
    VALUES (:identifier, 0, NULL, :updated_at)
    ON CONFLICT(identifier) DO UPDATE SET
        failed_count  = 0,
        locked_until  = NULL,
        updated_at    = :updated_at
    SQL);
    $stmt->execute([
        ':identifier' => $identifier,
        ':updated_at' => (new DateTime('now'))->format('Y-m-d H:i:s'),
    ]);
}

/**
 * 計算預算狀態（類別預算 / 帳本預算共用）
 *
 * 整數交叉相乘判定，避免浮點誤差：
 * - expense * 100 >= budget * 100  → danger (>=100%)
 * - expense * 100 >= budget * 80   → warn   (>=80%)
 * - 其他                           → ok
 *
 * @param int $expenseCents 已支出金額（整數分）
 * @param int $budgetCents  預算金額（整數分，>0）
 * @return string 'ok' | 'warn' | 'danger'
 */
function calcBudgetStatus(int $expenseCents, int $budgetCents): string
{
    if ($budgetCents <= 0) {
        return 'ok';
    }
    if ($expenseCents * 100 >= $budgetCents * 100) {
        return 'danger';
    }
    if ($expenseCents * 100 >= $budgetCents * 80) {
        return 'warn';
    }
    return 'ok';
}

/**
 * 取得預算狀態標籤文字
 */
function getBudgetStatusLabel(string $status): string
{
    return match ($status) {
        'danger' => '已超過預算',
        'warn'   => '接近預算上限',
        default  => '預算尚充足',
    };
}

/**
 * 取得預算使用率百分比（整數，向下取整）
 */
function getBudgetPercent(int $expenseCents, int $budgetCents): int
{
    if ($budgetCents <= 0) {
        return 0;
    }
    return (int) floor($expenseCents * 100 / $budgetCents);
}

/**
 * 內建常用分類預設清單（單一來源）。
 *
 * add_entry.php / edit_entry.php 的「常用分類」下拉選單與
 * category_budget.php 的類別選項聯集皆使用本清單，避免多處硬編碼漂移。
 * @return string[] 預設分類名稱陣列（依固定順序）
 */
function defaultEntryCategories(): array
{
    return ['餐費', '交通', '娛樂', '醫療', '薪資', '水電瓦斯', '日用品', '其他'];
}

/**
 * 取得類別預算可選分類：預設、全站啟用分類與本帳本已使用分類的去重聯集。
 * @return string[]
 */
function ledgerBudgetCategories(PDO $pdo, int $ledgerId): array
{
    $categories = defaultEntryCategories();

    $stmt = $pdo->prepare('SELECT name FROM categories WHERE is_active = 1 ORDER BY name');
    $stmt->execute();
    $activeCategories = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $stmt = $pdo->prepare("SELECT DISTINCT category FROM entries WHERE ledger_id = :ledger_id AND deleted = 0 AND category <> '' ORDER BY category");
    $stmt->execute([':ledger_id' => $ledgerId]);
    $entryCategories = $stmt->fetchAll(PDO::FETCH_COLUMN);

    foreach (array_merge($activeCategories, $entryCategories) as $category) {
        if (!in_array($category, $categories, true)) {
            $categories[] = $category;
        }
    }

    return $categories;
}

/**
 * 驗證使用者對帳本的存取權限並回傳帳本資料。
 *
 * @param PDO $pdo
 * @param int $ledgerId
 * @param int $userId
 * @return array|false 帳本資料陣列 (name, archived, role)，失敗回傳 false
 */
function getLedgerWithAccess(PDO $pdo, int $ledgerId, int $userId): array|false
{
    $stmt = $pdo->prepare('
        SELECT l.name, l.archived, la.role
        FROM ledgers l
        INNER JOIN ledger_access la ON la.ledger_id = l.id
        WHERE l.id = :ledger_id
          AND la.user_id = :user_id
        LIMIT 1
    ');
    $stmt->execute([':ledger_id' => $ledgerId, ':user_id' => $userId]);
    return $stmt->fetch() ?: false;
}

/**
 * 解析月結查詢期間；自訂日期優先，空值以台北當月邊界補齊。
 * @return array [startDate, endDate, errorMessage]
 */
function parseDateRange(mixed $startDateRaw, mixed $endDateRaw, mixed $ymRaw = ''): array
{
    if ($startDateRaw === '' && $endDateRaw === '' && $ymRaw !== '') {
        return is_string($ymRaw) ? parseYm($ymRaw) : ['', '', '年月格式錯誤，應為 YYYY-MM'];
    }
    if (!is_string($startDateRaw) || ($startDateRaw !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $startDateRaw) || !isValidDate($startDateRaw)))) {
        return ['', '', '開始日期格式不正確，應為 YYYY-MM-DD。'];
    }
    if (!is_string($endDateRaw) || ($endDateRaw !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $endDateRaw) || !isValidDate($endDateRaw)))) {
        return ['', '', '結束日期格式不正確，應為 YYYY-MM-DD。'];
    }

    $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei'));
    $startDate = $startDateRaw === '' ? $today->format('Y-m-01') : $startDateRaw;
    $endDate = $endDateRaw === '' ? $today->format('Y-m-t') : $endDateRaw;
    return [$startDate, $endDate, $endDate < $startDate ? '結束日期不得早於開始日期。' : ''];
}

/** 將舊月結路由統一交由現行入口驗證及處理。 */
function redirectToStatementPreview(): void
{
    $query = array_intersect_key($_GET, array_flip(['ledger_id', 'ym', 'start_date', 'end_date']));
    redirect('./export_pdf.php?' . http_build_query($query));
}

/**
 * 查詢明細與彙總資料，回傳 [$entries, $monthlyStats, $error]。
 *
 * @param PDO $pdo
 * @param int $userId
 * @param int $ledgerId
 * @param string $startDate
 * @param string $endDate
 * @return array [entries, monthlyStats, errorMessage]
 */
function fetchEntriesWithStats(PDO $pdo, int $userId, int $ledgerId, string $startDate, string $endDate): array
{
    $entries = [];
    $monthlyStats = [];
    $error = '';

    // 查詢詳細記錄
    try {
        $stmt = $pdo->prepare('
            SELECT e.entry_date, e.type, e.amount_cents, e.category, e.note, u.username,
                   e.currency, e.exchange_rate, e.original_amount_cents
            FROM entries e
            INNER JOIN ledger_access la ON la.ledger_id = e.ledger_id AND la.user_id = :user_id
            INNER JOIN users u ON u.id = e.user_id
            WHERE e.ledger_id = :ledger_id
              AND e.deleted = 0
              AND e.entry_date BETWEEN :startDate AND :endDate
            ORDER BY e.entry_date DESC, e.id DESC
        ');
        $stmt->execute([
            ':user_id'   => $userId,
            ':ledger_id' => $ledgerId,
            ':startDate' => $startDate,
            ':endDate'   => $endDate,
        ]);
        $entries = $stmt->fetchAll();
    } catch (Throwable $e) {
        logError('fetchEntriesWithStats detail query failed: ' . $e->getMessage());
        $error = '報表查詢失敗，請稍後再試。';
        return [[], [], $error];
    }

    // 查詢月度彙總
    try {
        $stmt = $pdo->prepare('
            SELECT
                strftime(\'%Y-%m\', e.entry_date) AS ym,
                SUM(CASE WHEN e.type = \'income\' THEN e.amount_cents ELSE 0 END) AS income_cents,
                SUM(CASE WHEN e.type = \'expense\' THEN e.amount_cents ELSE 0 END) AS expense_cents,
                SUM(CASE WHEN e.type = \'transfer\' THEN e.amount_cents ELSE 0 END) AS transfer_cents
            FROM entries e
            INNER JOIN ledger_access la ON la.ledger_id = e.ledger_id AND la.user_id = :user_id
            WHERE e.ledger_id = :ledger_id
              AND e.deleted = 0
              AND e.entry_date BETWEEN :startDate AND :endDate
            GROUP BY ym
            ORDER BY ym
        ');
        $stmt->execute([
            ':user_id'   => $userId,
            ':ledger_id' => $ledgerId,
            ':startDate' => $startDate,
            ':endDate'   => $endDate,
        ]);
        $monthlyStats = $stmt->fetchAll();
    } catch (Throwable $e) {
        logError('fetchEntriesWithStats summary query failed: ' . $e->getMessage());
        $error = '報表查詢失敗，請稍後再試。';
        return [[], [], $error];
    }

    return [$entries, $monthlyStats, $error];
}

/**
 * 處理收據圖片上傳（SEC-02）。
 *
 * - 檢查上傳成功、大小上限 5MB、MIME Type（finfo_file）與副檔名（jpeg/png/webp）
 * - 以 bin2hex(random_bytes(16)) 強制重新命名，禁止保留原始檔名
 * - 儲存於 private_data/uploads/（目錄權限 0770、檔案權限 0640），回傳相對路徑；失敗回傳 false（不中斷主流程）
 * - 供 add_entry.php、edit_entry.php 共用
 *
 * @return string|false 相對路徑（如 private_data/uploads/abc123.jpg）或 false
 */
function handleReceiptUpload(): string|false
{
    $file = $_FILES['receipt'] ?? null;
    if (!is_array($file)) {
        return false;
    }

    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) {
        return false;
    }
    if ($error !== UPLOAD_ERR_OK) {
        return false;
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    $size    = (int) ($file['size'] ?? 0);
    if ($tmpName === '' || !is_file($tmpName)) {
        return false;
    }
    if ($size > 5 * 1024 * 1024) {
        return false;
    }

    // MIME Type 檢查（finfo_file，不依賴 extension）
    // fileinfo 擴充未啟用時不得呼叫 finfo_open()（會 Fatal Error 造成 HTTP 500），
    // 改走既有的錯誤路徑回傳 false，由呼叫端顯示上傳失敗訊息（同 import_csv.php 的防禦）
    if (!function_exists('finfo_open')) {
        logError('receipt upload: 主機未啟用 fileinfo 擴充，無法上傳收據。');
        return false;
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo === false) {
        logError('receipt upload: finfo_open failed (fileinfo extension unavailable)');
        return false;
    }
    $mime = finfo_file($finfo, $tmpName);
    finfo_close($finfo);
    $allowedMime = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($allowedMime[$mime])) {
        return false;
    }
    $ext = $allowedMime[$mime];

    // 目標目錄（權限 0770）
    $uploadDir = __DIR__ . '/private_data/uploads';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0770, true) && !is_dir($uploadDir)) {
        return false;
    }

    // 亂數重新命名（bin2hex(random_bytes(16)) + 副檔名）
    $filename = bin2hex(random_bytes(16)) . '.' . $ext;
    $destPath = $uploadDir . '/' . $filename;
    if (!@move_uploaded_file($tmpName, $destPath)) {
        return false;
    }

    // 儲存後再次以 finfo_file 確認實際檔案內容仍為允許的圖片（防上傳期間被替換）
    $verifyMime = '';
    $verifyFinfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($verifyFinfo) {
        $verifyMime = finfo_file($verifyFinfo, $destPath);
        finfo_close($verifyFinfo);
    }
    if (!in_array($verifyMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        @unlink($destPath);
        return false;
    }

    @chmod($destPath, 0640);
    return 'private_data/uploads/' . $filename;
}

/**
 * 輸出共用的頁面框架（side nav, header, footer）。
 *
 * @param array $user 當前使用者資料
 * @param string $pageTitle 頁面標題
 * @param string $ledgerName 帳本名稱
 * @param string $subText 副標題文字（如查詢期間）
 * @param string $content 主要內容 HTML
 * @param array $actions 動作按鈕陣列 [['text' => '...', 'href' => '...', 'class' => '...'], ...]
 */
function renderPdfExportPage(array $user, string $pageTitle, string $ledgerName, string $subText, string $content, array $actions = []): void
{
    $defaultActions = [
        ['text' => '返回月結單', 'href' => './export_pdf.php?ledger_id=' . h((string) ($_GET['ledger_id'] ?? '')), 'class' => 'btn primary'],
        ['text' => '返回帳本詳情', 'href' => './ledger.php?ledger_id=' . h((string) ($_GET['ledger_id'] ?? '')), 'class' => 'btn secondary'],
    ];
    $actions = $actions ?: $defaultActions;
    ?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo h($pageTitle); ?> - 全家人記帳系統</title>
    <link rel="stylesheet" href="./assets/style.css?v=20261115-8">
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
                <a class="nav-item" href="./ledgers.php">帳本列表</a>
                <a class="nav-item" href="<?php echo !empty($_GET['ledger_id']) ? './add_entry.php?ledger_id=' . h((string) $_GET['ledger_id']) : './ledgers.php'; ?>">新增記錄</a>
                <a class="nav-item" href="./calendar.php">行事曆檢視</a>
                <a class="nav-item" href="./change_password.php">變更密碼</a>
                <?php if ($user['role'] === 'admin'): ?>
                    <p class="nav-h">後台</p>
                    <a class="nav-item" href="./admin/users.php">使用者管理</a>
                    <a class="nav-item" href="./admin/ledgers.php">帳本管理</a>
                    <a class="nav-item" href="./admin/audit_log.php">操作紀錄</a>
                <?php endif; ?>
            </nav>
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
                        <h1><?php echo h($pageTitle); ?></h1>
                        <p class="sub">帳本：<strong><?php echo h($ledgerName); ?></strong><?php echo $subText ? '　·　' . $subText : ''; ?></p>
                    </div>
                </div>

                <?php echo $content; ?>

                <?php if (!empty($actions)): ?>
                    <?php foreach ($actions as $action): ?>
                        <p><a href="<?php echo h($action['href']); ?>" class="<?php echo h($action['class']); ?>"><?php echo h($action['text']); ?></a></p>
                    <?php endforeach; ?>
                <?php endif; ?>
            </main>
        </div>
    </div>

    <script src="./assets/app.js?v=20261127-print"></script>
</body>
</html>
    <?php
}

/**
 * 解析年月參數 (YYYY-MM)，回傳該月起迄日期。
 *
 * @param string $ymRaw 年月字串（YYYY-MM 格式）
 * @return array [$startDate, $endDate, $errorMessage] 空字串表示無誤
 */
function parseYm(string $ymRaw): array
{
    // 年份範圍常數：往前 50 年、往後 10 年（使用 defined() 避免重複定義 Notice）
    if (!defined('YM_MIN_YEAR')) {
        define('YM_MIN_YEAR', (int)date('Y') - 50);
    }
    if (!defined('YM_MAX_YEAR')) {
        define('YM_MAX_YEAR', (int)date('Y') + 10);
    }

    if (!preg_match('/^(\d{4})-(\d{2})$/', $ymRaw, $m)) {
        return ['', '', '年月格式錯誤，應為 YYYY-MM'];
    }
    $y = (int)$m[1];
    $mo = (int)$m[2];
    if ($mo < 1 || $mo > 12 || $y < YM_MIN_YEAR || $y > YM_MAX_YEAR) {
        return ['', '', '年月數值超出合理範圍'];
    }
    $tz = new DateTimeZone('Asia/Taipei');
    $start = new DateTimeImmutable("{$y}-{$mo}-01", $tz);
    $end = $start->modify('last day of this month')->setTime(23, 59, 59);
    return [$start->format('Y-m-d'), $end->format('Y-m-d'), ''];
}

/**
 * 檔名安全化：移除控制字元、路徑遍歷字元，僅保留 Unicode 字母、數字、空格、底線、連字號。
 *
 * @param string $name 原始檔名
 * @return string 安全化後檔名（限制 100 字）
 */
function sanitizeFilename(string $name): string
{
    // 先移除控制字元（含 \r\n 防標頭注入）
    $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name);
    // 再 Unicode 過濾：保留字母、數字、空格、底線、連字號
    $name = preg_replace('/[^\p{L}\p{N} _-]/u', '', $name);
    return mb_substr($name, 0, 100, 'UTF-8');
}

/**
 * 匯出專用查詢：回傳已 execute() 的 PDOStatement 供串流 fetch。
 * 不含彙總，供 CSV/JSON 共用。
 *
 * @param PDO $pdo
 * @param int $userId
 * @param int $ledgerId
 * @param string $startDate
 * @param string $endDate
 * @return PDOStatement
 * @throws Throwable
 */
function fetchEntriesForExport(PDO $pdo, int $userId, int $ledgerId, string $startDate, string $endDate): \PDOStatement
{
    $stmt = $pdo->prepare('
        SELECT e.entry_date, e.type, e.amount_cents, e.category, e.note, u.username,
               e.currency, e.exchange_rate, e.original_amount_cents
        FROM entries e
        INNER JOIN users u ON u.id = e.user_id
        INNER JOIN ledger_access la ON la.ledger_id = e.ledger_id AND la.user_id = :user_id
        WHERE e.ledger_id = :ledger_id
          AND e.deleted = 0
          AND e.entry_date BETWEEN :startDate AND :endDate
        ORDER BY e.entry_date DESC, e.id DESC
    ');
    $stmt->execute([
        ':user_id'   => $userId,
        ':ledger_id' => $ledgerId,
        ':startDate' => $startDate,
        ':endDate'   => $endDate,
    ]);
    return $stmt;
}

/**
 * 單筆傳票查詢：回傳記錄陣列或 false。
 *
 * @param PDO $pdo
 * @param int $userId
 * @param int $ledgerId
 * @param int $entryId
 * @return array|false
 */
function getEntryForVoucher(PDO $pdo, int $userId, int $ledgerId, int $entryId): array|false
{
    $stmt = $pdo->prepare('
        SELECT e.id, e.entry_date, e.type, e.amount_cents, e.category, e.note, u.username, l.name AS ledger_name,
               e.currency, e.exchange_rate, e.original_amount_cents
        FROM entries e
        INNER JOIN users u ON u.id = e.user_id
        INNER JOIN ledgers l ON l.id = e.ledger_id
        INNER JOIN ledger_access la ON la.ledger_id = e.ledger_id AND la.user_id = :user_id
        WHERE e.id = :entry_id
          AND e.ledger_id = :ledger_id
          AND e.deleted = 0
        LIMIT 1
    ');
    $stmt->execute([
        ':user_id'   => $userId,
        ':ledger_id' => $ledgerId,
        ':entry_id'  => $entryId,
    ]);
    return $stmt->fetch() ?: false;
}

/**
 * 組裝雙重 Content-Disposition 標頭值（RFC 5987 filename* + 兼容性 filename）。
 *
 * @param string $filename 原始檔名
 * @return string 標頭值，如 'attachment; filename="abc.csv"; filename*=UTF-8''abc.csv'
 */
function buildContentDisposition(string $filename): string
{
    // ASCII 安全化：非字母數字底線連字號點號替換為底線
    $asciiName = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $filename);
    // RFC 5987 編碼
    $encodedName = rawurlencode($filename);
    return 'attachment; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . $encodedName;
}

/**
 * 將整數分金額格式化為表單輸入用字串（不含千分位逗號，整數時省略 .00）。
 * 例如 50000 -> '500'，50050 -> '500.50'。
 */
function formatCentsInput(int $cents): string
{
    $abs       = abs($cents);
    $dollars   = intdiv($abs, 100);
    $centsPart = $abs % 100;
    if ($centsPart === 0) {
        return (string) $dollars;
    }
    return $dollars . '.' . str_pad((string) $centsPart, 2, '0', STR_PAD_LEFT);
}

/**
 * 以純整數運算計算占比字串（精確至小數點後一位，不使用 FLOAT）。
 */
function formatPercentTenths(int $part, int $whole): string
{
    if ($whole <= 0 || $part <= 0) {
        return '0.0%';
    }
    $tenths = intdiv($part * 1000 + intdiv($whole, 2), $whole);
    return intdiv($tenths, 10) . '.' . ($tenths % 10) . '%';
}

/**
 * 預設常用分攤對象清單（供尚未累積紀錄的帳本快速點選）。
 *
 * @return string[]
 */
function defaultSplitTargets(): array
{
    return ['爸', '媽', '兒子', '女兒', '兄弟姊妹', '親戚', '朋友'];
}

/**
 * 取得該帳本曾使用過的分攤對象（依使用次數與近期優先，供篩選下拉與報表用）。
 *
 * @return string[]
 */
function getLedgerSplitTargets(PDO $pdo, int $ledgerId, int $limit = 50): array
{
    $stmt = $pdo->prepare('
        SELECT s.target
        FROM entry_splits s
        INNER JOIN entries e ON e.id = s.entry_id
        WHERE e.ledger_id = :ledger_id
          AND e.deleted = 0
          AND s.target != \'\'
        GROUP BY s.target
        ORDER BY COUNT(*) DESC, MAX(s.id) DESC
        LIMIT :limit
    ');
    $stmt->bindValue(':ledger_id', $ledgerId, PDO::PARAM_INT);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * 取得表單快速點選用的對象清單：先列該帳本常用對象，再補入預設對象（去重）。
 *
 * @return string[]
 */
function getSuggestedSplitTargets(PDO $pdo, int $ledgerId): array
{
    $used = getLedgerSplitTargets($pdo, $ledgerId, 20);
    $merged = $used;
    foreach (defaultSplitTargets() as $t) {
        if (!in_array($t, $merged, true)) {
            $merged[] = $t;
        }
    }
    return $merged;
}

/**
 * 批次查詢多筆傳票的分攤明細，回傳 [entry_id => [['id'=>..,'target'=>..,'amount_cents'=>..], ...]]。
 *
 * @param int[] $entryIds
 * @return array<int, array<int, array{id:int, target:string, amount_cents:int}>>
 */
function fetchSplitsByEntryIds(PDO $pdo, array $entryIds): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $entryIds),
        static fn (int $id): bool => $id > 0
    )));
    if (!$ids) {
        return [];
    }

    $placeholders = [];
    $params = [];
    foreach ($ids as $i => $id) {
        $key = ':eid' . $i;
        $placeholders[] = $key;
        $params[$key] = $id;
    }

    $sql = 'SELECT id, entry_id, target, amount_cents
            FROM entry_splits
            WHERE entry_id IN (' . implode(',', $placeholders) . ')
            ORDER BY id ASC';
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, PDO::PARAM_INT);
    }
    $stmt->execute();

    $grouped = [];
    while ($row = $stmt->fetch()) {
        $eid = (int) $row['entry_id'];
        $grouped[$eid][] = [
            'id'           => (int) $row['id'],
            'target'       => (string) $row['target'],
            'amount_cents' => (int) $row['amount_cents'],
        ];
    }
    return $grouped;
}

/**
 * 解析並嚴格驗證表單送出的對象分攤明細（純整數台幣分計算，不含 FLOAT）。
 *
 * @param mixed $rawTargets POST split_target 陣列
 * @param mixed $rawAmounts POST split_amount 陣列
 * @param int   $totalCents 主傳票台幣總金額（整數分）
 * @return array{splits: array<int, array{target:string, amount_cents:int}>, formRows: array<int, array{target:string, amount:string}>, error: string}
 */
function parseAndValidateSplits(mixed $rawTargets, mixed $rawAmounts, int $totalCents): array
{
    $targets = is_array($rawTargets) ? array_values($rawTargets) : [];
    $amounts = is_array($rawAmounts) ? array_values($rawAmounts) : [];
    $count   = max(count($targets), count($amounts));

    $formRows = [];
    $merged   = [];
    $error    = '';

    for ($i = 0; $i < $count; $i++) {
        $t = is_string($targets[$i] ?? null) ? trim($targets[$i]) : '';
        $a = is_string($amounts[$i] ?? null) ? trim($amounts[$i]) : '';

        if ($t === '' && $a === '') {
            continue;
        }

        $formRows[] = ['target' => $t, 'amount' => $a];

        if ($error !== '') {
            continue;
        }

        if ($t === '') {
            $error = '請為每一筆分攤輸入對象名稱（例如：爸、媽、兒子、女兒）。';
            continue;
        }
        $tLen = function_exists('mb_strlen') ? mb_strlen($t, 'UTF-8') : strlen($t);
        if ($tLen > 50) {
            $error = '分攤對象名稱最多 50 個字。';
            continue;
        }

        $aNorm = str_replace(',', '', $a);
        $cents = parseAmountCents($aNorm, 10);
        if ($aNorm === '' || $cents === false || $cents <= 0) {
            $error = '對象「' . $t . '」的分攤金額必須是大於 0 的正確數字（例如 500 或 500.50）。';
            continue;
        }

        if (!isset($merged[$t])) {
            $merged[$t] = 0;
        }
        $merged[$t] += $cents;
    }

    if ($error !== '') {
        return ['splits' => [], 'formRows' => $formRows, 'error' => $error];
    }

    if (!$merged) {
        return ['splits' => [], 'formRows' => [], 'error' => ''];
    }

    if ($totalCents <= 0) {
        return [
            'splits'   => [],
            'formRows' => $formRows,
            'error'    => '台幣總金額必須大於 0 才能設定對象分攤。',
        ];
    }

    $splits   = [];
    $sumCents = 0;
    foreach ($merged as $targetName => $cents) {
        $splits[]  = ['target' => $targetName, 'amount_cents' => $cents];
        $sumCents += $cents;
    }

    if ($sumCents !== $totalCents) {
        $diff = $totalCents - $sumCents;
        if ($diff > 0) {
            $msg = '分攤合計（' . formatCents($sumCents) . '）與台幣總金額（' . formatCents($totalCents) . '）不符，尚差 ' . formatCents($diff) . ' 元，請調整或點選「一鍵均分」。';
        } else {
            $msg = '分攤合計（' . formatCents($sumCents) . '）超出台幣總金額（' . formatCents($totalCents) . '）共 ' . formatCents(-$diff) . ' 元，請調整或點選「一鍵均分」。';
        }
        return ['splits' => [], 'formRows' => $formRows, 'error' => $msg];
    }

    return ['splits' => $splits, 'formRows' => $formRows, 'error' => ''];
}

/**
 * 覆寫儲存單筆傳票的分攤明細（呼叫端需已開啟 transaction）。
 *
 * @param array<int, array{target:string, amount_cents:int}> $splits
 */
function saveEntrySplits(PDO $pdo, int $entryId, array $splits): void
{
    $del = $pdo->prepare('DELETE FROM entry_splits WHERE entry_id = :entry_id');
    $del->execute([':entry_id' => $entryId]);

    if (!$splits) {
        return;
    }

    $ins = $pdo->prepare('
        INSERT INTO entry_splits (entry_id, target, amount_cents)
        VALUES (:entry_id, :target, :amount_cents)
    ');
    foreach ($splits as $sp) {
        $ins->execute([
            ':entry_id'     => $entryId,
            ':target'       => $sp['target'],
            ':amount_cents' => (int) $sp['amount_cents'],
        ]);
    }
}
