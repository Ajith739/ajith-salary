<?php
/**
 * Financial Calculation Engine
 *
 * Separates pure calculation from persistence, uses index-friendly date range queries,
 * request-scoped caching, batch monthly queries, and transactional balance cascading.
 */

require_once __DIR__ . '/calendar.php';
require_once __DIR__ . '/functions.php';

$GLOBALS['__finance_cache'] = [];

/**
 * Clear per-request financial caches for a user after any write.
 */
function invalidateFinanceCache(int $userId): void {
    unset($GLOBALS['__finance_cache'][$userId]);
}

/**
 * Fetch active recurring expenses for user (cached per request).
 */
function getActiveRecurringExpenses(int $userId): array {
    if (isset($GLOBALS['__finance_cache'][$userId]['recurring'])) {
        return $GLOBALS['__finance_cache'][$userId]['recurring'];
    }
    $db = getDB();
    $stmt = $db->prepare(
        'SELECT id, name, amount, category, frequency, custom_days, start_date, next_due_date, active, notes
         FROM recurring_expenses WHERE user_id = ? AND active = 1 ORDER BY amount DESC'
    );
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll();
    $GLOBALS['__finance_cache'][$userId]['recurring'] = $rows;
    return $rows;
}

/**
 * Fetch active loans for user (cached per request).
 */
function getActiveLoans(int $userId): array {
    if (isset($GLOBALS['__finance_cache'][$userId]['active_loans'])) {
        return $GLOBALS['__finance_cache'][$userId]['active_loans'];
    }
    $db = getDB();
    $stmt = $db->prepare(
        'SELECT id, loan_name, principal, annual_interest_rate, tenure_months, start_date, emi_amount, total_interest, total_payable, active, notes
         FROM loans WHERE user_id = ? AND active = 1 ORDER BY created_at DESC'
    );
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll();
    $GLOBALS['__finance_cache'][$userId]['active_loans'] = $rows;
    return $rows;
}

/**
 * Pure calculation of monthly financial metrics without writing to DB.
 * Accepts optional pre-fetched aggregates for batch generation.
 */
function computeMonthlyFinancialData(int $userId, int $year, int $month, array $prefetched = []): array {
    $db = getDB();
    $settings = $prefetched['settings'] ?? getUserSettings($userId);
    $range = getMonthDateRange($year, $month);

    $workingDays = getWorkingDays($year, $month, $settings);
    $travelExpense = $workingDays * (float)$settings['daily_travel_cost'];
    $salary = (float)$settings['salary'];

    if (array_key_exists('additional_income', $prefetched)) {
        $additionalIncome = (float)$prefetched['additional_income'];
    } else {
        $stmt = $db->prepare(
            "SELECT COALESCE(SUM(amount), 0) AS total FROM income
             WHERE user_id = ? AND income_type != 'salary' AND income_date >= ? AND income_date < ?"
        );
        $stmt->execute([$userId, $range['start'], $range['end']]);
        $additionalIncome = (float)$stmt->fetchColumn();
    }

    $totalIncome = $salary + $additionalIncome;
    $rechargeExpense = calculateMonthlyRecharge($userId, $year, $month);
    $recurringExpense = calculateRecurringExpenses($userId, $year, $month);

    if (array_key_exists('personal_expense', $prefetched)) {
        $personalExpense = (float)$prefetched['personal_expense'];
    } else {
        $stmt = $db->prepare(
            'SELECT COALESCE(SUM(amount), 0) AS total FROM expenses
             WHERE user_id = ? AND expense_date >= ? AND expense_date < ?'
        );
        $stmt->execute([$userId, $range['start'], $range['end']]);
        $personalExpense = (float)$stmt->fetchColumn();
    }

    if (array_key_exists('friend_money', $prefetched)) {
        $friendMoney = (float)$prefetched['friend_money'];
    } else {
        $stmt = $db->prepare(
            "SELECT COALESCE(SUM(amount), 0) AS total FROM friend_transactions
             WHERE user_id = ? AND type = 'given' AND transaction_date >= ? AND transaction_date < ?"
        );
        $stmt->execute([$userId, $range['start'], $range['end']]);
        $friendMoney = (float)$stmt->fetchColumn();
    }

    $emiTotal = calculateMonthlyEMI($userId, $year, $month);

    $totalExpenses = $travelExpense + $rechargeExpense + $recurringExpense +
                     $personalExpense + $friendMoney + $emiTotal;

    $savings = $totalIncome - $totalExpenses;
    $savingsRate = ($totalIncome > 0) ? round(($savings / $totalIncome) * 100, 2) : 0;

    $openingBalance = array_key_exists('opening_balance', $prefetched)
        ? (float)$prefetched['opening_balance']
        : getPreviousClosingBalance($userId, $year, $month);
    $closingBalance = $openingBalance + $savings;

    return [
        'year' => $year,
        'month' => $month,
        'working_days' => $workingDays,
        'salary' => $salary,
        'additional_income' => $additionalIncome,
        'total_income' => $totalIncome,
        'travel_expense' => $travelExpense,
        'recharge_expense' => $rechargeExpense,
        'recurring_expense' => $recurringExpense,
        'personal_expense' => $personalExpense,
        'friend_money' => $friendMoney,
        'emi_total' => $emiTotal,
        'total_expenses' => $totalExpenses,
        'savings' => $savings,
        'savings_rate' => $savingsRate,
        'opening_balance' => $openingBalance,
        'closing_balance' => $closingBalance
    ];
}

/**
 * Persist a computed monthly financial record cleanly via UPSERT.
 */
function saveMonthlyFinancialRecord(int $userId, int $year, int $month, array $data): void {
    $db = getDB();
    $stmt = $db->prepare(
        'INSERT INTO monthly_financials
         (user_id, year, month, working_days, salary, additional_income, travel_expense,
          recharge_expense, recurring_expense, personal_expense, friend_money, emi_total,
          total_income, total_expenses, savings, savings_rate, opening_balance, closing_balance, is_generated)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
         ON DUPLICATE KEY UPDATE
          working_days = VALUES(working_days), salary = VALUES(salary),
          additional_income = VALUES(additional_income), travel_expense = VALUES(travel_expense),
          recharge_expense = VALUES(recharge_expense), recurring_expense = VALUES(recurring_expense),
          personal_expense = VALUES(personal_expense), friend_money = VALUES(friend_money),
          emi_total = VALUES(emi_total), total_income = VALUES(total_income),
          total_expenses = VALUES(total_expenses), savings = VALUES(savings),
          savings_rate = VALUES(savings_rate), opening_balance = VALUES(opening_balance),
          closing_balance = VALUES(closing_balance), is_generated = 1,
          updated_at = NOW()'
    );
    $stmt->execute([
        $userId, $year, $month,
        $data['working_days'], $data['salary'], $data['additional_income'],
        $data['travel_expense'], $data['recharge_expense'], $data['recurring_expense'],
        $data['personal_expense'], $data['friend_money'], $data['emi_total'],
        $data['total_income'], $data['total_expenses'], $data['savings'],
        $data['savings_rate'], $data['opening_balance'], $data['closing_balance']
    ]);
}

/**
 * Cascade opening and closing balances to any subsequent stored monthly_financials rows.
 */
function recalculateSubsequentBalances(int $userId, int $fromYear, int $fromMonth, float $closingBalance): void {
    $db = getDB();
    $stmt = $db->prepare(
        'SELECT id, year, month, savings FROM monthly_financials
         WHERE user_id = ? AND (year > ? OR (year = ? AND month > ?))
         ORDER BY year ASC, month ASC'
    );
    $stmt->execute([$userId, $fromYear, $fromYear, $fromMonth]);
    $rows = $stmt->fetchAll();

    if (empty($rows)) {
        return;
    }

    $upd = $db->prepare(
        'UPDATE monthly_financials SET opening_balance = ?, closing_balance = ?, updated_at = NOW() WHERE id = ? AND user_id = ?'
    );
    $runningClosing = $closingBalance;
    foreach ($rows as $row) {
        $opening = $runningClosing;
        $runningClosing = $opening + (float)$row['savings'];
        $upd->execute([$opening, $runningClosing, $row['id'], $userId]);
        unset($GLOBALS['__finance_cache'][$userId]['monthly'][$row['year'] . '-' . $row['month']]);
    }
}

/**
 * Generate or recalculate and persist monthly financial record (call on mutations).
 * Cascades subsequent affected balances safely inside a DB transaction.
 */
function generateMonthlyFinancialRecord(int $userId, int $year, int $month): array {
    $db = getDB();
    $startedTx = false;
    if (!$db->inTransaction()) {
        $db->beginTransaction();
        $startedTx = true;
    }

    try {
        $data = computeMonthlyFinancialData($userId, $year, $month);
        saveMonthlyFinancialRecord($userId, $year, $month, $data);
        recalculateSubsequentBalances($userId, $year, $month, $data['closing_balance']);

        if ($startedTx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    invalidateFinanceCache($userId);
    $GLOBALS['__finance_cache'][$userId]['monthly'][$year . '-' . $month] = $data;
    return $data;
}

/**
 * Read-optimized retrieval for a single month:
 * Uses request cache -> existing monthly_financials row -> generates only if missing.
 */
function getMonthlyFinancialRecord(int $userId, int $year, int $month): array {
    $key = $year . '-' . $month;
    if (isset($GLOBALS['__finance_cache'][$userId]['monthly'][$key])) {
        return $GLOBALS['__finance_cache'][$userId]['monthly'][$key];
    }

    $db = getDB();
    $stmt = $db->prepare(
        'SELECT working_days, salary, additional_income, travel_expense, recharge_expense,
                recurring_expense, personal_expense, friend_money, emi_total,
                total_income, total_expenses, savings, savings_rate, opening_balance, closing_balance, is_generated
         FROM monthly_financials WHERE user_id = ? AND year = ? AND month = ? LIMIT 1'
    );
    $stmt->execute([$userId, $year, $month]);
    $row = $stmt->fetch();

    if ($row && (int)$row['is_generated'] === 1) {
        $formatted = [
            'year' => $year,
            'month' => $month,
            'working_days' => (int)$row['working_days'],
            'salary' => (float)$row['salary'],
            'additional_income' => (float)$row['additional_income'],
            'total_income' => (float)$row['total_income'],
            'travel_expense' => (float)$row['travel_expense'],
            'recharge_expense' => (float)$row['recharge_expense'],
            'recurring_expense' => (float)$row['recurring_expense'],
            'personal_expense' => (float)$row['personal_expense'],
            'friend_money' => (float)$row['friend_money'],
            'emi_total' => (float)$row['emi_total'],
            'total_expenses' => (float)$row['total_expenses'],
            'savings' => (float)$row['savings'],
            'savings_rate' => (float)$row['savings_rate'],
            'opening_balance' => (float)$row['opening_balance'],
            'closing_balance' => (float)$row['closing_balance']
        ];
        $GLOBALS['__finance_cache'][$userId]['monthly'][$key] = $formatted;
        return $formatted;
    }

    return generateMonthlyFinancialRecord($userId, $year, $month);
}

/**
 * Batch-fetch (and optionally generate missing) monthly_financials for a list of ['year' => Y, 'month' => M].
 * Eliminates N+1 loops on dashboard and analytics pages.
 */
function getMonthlyFinancialsBatch(int $userId, array $periods, bool $generateMissing = false): array {
    if (empty($periods)) {
        return [];
    }

    $db = getDB();
    $uniquePairs = [];
    $tupleSqlParts = [];
    $tupleParams = [$userId];
    foreach ($periods as $p) {
        $y = (int)$p['year'];
        $m = (int)$p['month'];
        $k = $y . '-' . $m;
        if (!isset($uniquePairs[$k])) {
            $uniquePairs[$k] = ['year' => $y, 'month' => $m];
            $tupleSqlParts[] = '(?, ?)';
            $tupleParams[] = $y;
            $tupleParams[] = $m;
        }
    }

    $inTuples = implode(', ', $tupleSqlParts);

    $stmt = $db->prepare(
        "SELECT year, month, working_days, salary, additional_income, travel_expense, recharge_expense,
                recurring_expense, personal_expense, friend_money, emi_total,
                total_income, total_expenses, savings, savings_rate, opening_balance, closing_balance, is_generated
         FROM monthly_financials
         WHERE user_id = ? AND (year, month) IN ({$inTuples})"
    );
    $stmt->execute($tupleParams);
    $rows = $stmt->fetchAll();

    $byKey = [];
    foreach ($rows as $row) {
        $k = (int)$row['year'] . '-' . (int)$row['month'];
        $byKey[$k] = [
            'year' => (int)$row['year'],
            'month' => (int)$row['month'],
            'working_days' => (int)$row['working_days'],
            'salary' => (float)$row['salary'],
            'additional_income' => (float)$row['additional_income'],
            'total_income' => (float)$row['total_income'],
            'travel_expense' => (float)$row['travel_expense'],
            'recharge_expense' => (float)$row['recharge_expense'],
            'recurring_expense' => (float)$row['recurring_expense'],
            'personal_expense' => (float)$row['personal_expense'],
            'friend_money' => (float)$row['friend_money'],
            'emi_total' => (float)$row['emi_total'],
            'total_expenses' => (float)$row['total_expenses'],
            'savings' => (float)$row['savings'],
            'savings_rate' => (float)$row['savings_rate'],
            'opening_balance' => (float)$row['opening_balance'],
            'closing_balance' => (float)$row['closing_balance'],
            'is_generated' => (int)$row['is_generated']
        ];
        if ((int)$row['is_generated'] === 1) {
            $GLOBALS['__finance_cache'][$userId]['monthly'][$k] = $byKey[$k];
        }
    }

    if ($generateMissing) {
        $missing = [];
        foreach ($periods as $p) {
            $k = (int)$p['year'] . '-' . (int)$p['month'];
            if (!isset($byKey[$k]) || $byKey[$k]['is_generated'] !== 1) {
                $missing[] = ['year' => (int)$p['year'], 'month' => (int)$p['month']];
            }
        }

        if (!empty($missing)) {
            usort($missing, fn($a, $b) => ($a['year'] * 100 + $a['month']) <=> ($b['year'] * 100 + $b['month']));
            $first = $missing[0];
            $last = $missing[count($missing) - 1];
            $startDate = getMonthDateRange($first['year'], $first['month'])['start'];
            $endDate = getMonthDateRange($last['year'], $last['month'])['end'];

            // Fetch all missing aggregates in 3 grouped range queries instead of N*3 queries
            $incMap = [];
            $stmt = $db->prepare(
                "SELECT YEAR(income_date) AS y, MONTH(income_date) AS m, COALESCE(SUM(amount), 0) AS total
                 FROM income
                 WHERE user_id = ? AND income_type != 'salary' AND income_date >= ? AND income_date < ?
                 GROUP BY YEAR(income_date), MONTH(income_date)"
            );
            $stmt->execute([$userId, $startDate, $endDate]);
            foreach ($stmt->fetchAll() as $r) {
                $incMap[(int)$r['y'] . '-' . (int)$r['m']] = (float)$r['total'];
            }

            $expMap = [];
            $stmt = $db->prepare(
                "SELECT YEAR(expense_date) AS y, MONTH(expense_date) AS m, COALESCE(SUM(amount), 0) AS total
                 FROM expenses
                 WHERE user_id = ? AND expense_date >= ? AND expense_date < ?
                 GROUP BY YEAR(expense_date), MONTH(expense_date)"
            );
            $stmt->execute([$userId, $startDate, $endDate]);
            foreach ($stmt->fetchAll() as $r) {
                $expMap[(int)$r['y'] . '-' . (int)$r['m']] = (float)$r['total'];
            }

            $frMap = [];
            $stmt = $db->prepare(
                "SELECT YEAR(transaction_date) AS y, MONTH(transaction_date) AS m, COALESCE(SUM(amount), 0) AS total
                 FROM friend_transactions
                 WHERE user_id = ? AND type = 'given' AND transaction_date >= ? AND transaction_date < ?
                 GROUP BY YEAR(transaction_date), MONTH(transaction_date)"
            );
            $stmt->execute([$userId, $startDate, $endDate]);
            foreach ($stmt->fetchAll() as $r) {
                $frMap[(int)$r['y'] . '-' . (int)$r['m']] = (float)$r['total'];
            }

            $settings = getUserSettings($userId);

            $db->beginTransaction();
            try {
                foreach ($missing as $mp) {
                    $mk = $mp['year'] . '-' . $mp['month'];
                    $computed = computeMonthlyFinancialData($userId, $mp['year'], $mp['month'], [
                        'settings' => $settings,
                        'additional_income' => $incMap[$mk] ?? 0.0,
                        'personal_expense' => $expMap[$mk] ?? 0.0,
                        'friend_money' => $frMap[$mk] ?? 0.0
                    ]);
                    saveMonthlyFinancialRecord($userId, $mp['year'], $mp['month'], $computed);
                    $byKey[$mk] = $computed;
                    $GLOBALS['__finance_cache'][$userId]['monthly'][$mk] = $computed;
                }
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }
    }

    $result = [];
    foreach ($periods as $p) {
        $k = (int)$p['year'] . '-' . (int)$p['month'];
        $result[$k] = $byKey[$k] ?? [
            'year' => (int)$p['year'],
            'month' => (int)$p['month'],
            'working_days' => 0,
            'salary' => 0.0,
            'additional_income' => 0.0,
            'total_income' => 0.0,
            'travel_expense' => 0.0,
            'recharge_expense' => 0.0,
            'recurring_expense' => 0.0,
            'personal_expense' => 0.0,
            'friend_money' => 0.0,
            'emi_total' => 0.0,
            'total_expenses' => 0.0,
            'savings' => 0.0,
            'savings_rate' => 0.0,
            'opening_balance' => 0.0,
            'closing_balance' => 0.0
        ];
    }

    return $result;
}

/**
 * Get previous month's closing balance.
 */
function getPreviousClosingBalance(int $userId, int $year, int $month): float {
    $prevMonth = $month - 1;
    $prevYear = $year;
    if ($prevMonth < 1) {
        $prevMonth = 12;
        $prevYear--;
    }

    $prevKey = $prevYear . '-' . $prevMonth;
    if (isset($GLOBALS['__finance_cache'][$userId]['monthly'][$prevKey]['closing_balance'])) {
        return (float)$GLOBALS['__finance_cache'][$userId]['monthly'][$prevKey]['closing_balance'];
    }

    $db = getDB();
    $stmt = $db->prepare(
        'SELECT closing_balance FROM monthly_financials
         WHERE user_id = ? AND year = ? AND month = ? LIMIT 1'
    );
    $stmt->execute([$userId, $prevYear, $prevMonth]);
    $result = $stmt->fetchColumn();

    if ($result !== false) {
        return (float)$result;
    }

    $settings = getUserSettings($userId);
    return (float)$settings['current_cash'];
}

/**
 * Calculate recharge expense for a specific month.
 * Guarded against zero/negative intervals to prevent infinite loops.
 */
function calculateMonthlyRecharge(int $userId, int $year, int $month): float {
    $settings = getUserSettings($userId);

    $rechargeAmount = (float)$settings['recharge_amount'];
    $intervalDays = (int)$settings['recharge_interval_days'];
    $nextRecharge = $settings['next_recharge_date'];

    if (!$nextRecharge || $rechargeAmount <= 0 || $intervalDays <= 0) {
        return 0.0;
    }

    $rechargeDate = new DateTimeImmutable($nextRecharge);
    $range = getMonthDateRange($year, $month);
    $monthStart = new DateTimeImmutable($range['start']);
    $monthEnd = new DateTimeImmutable($range['last_day']);

    $total = 0.0;
    $step = new DateInterval('P' . $intervalDays . 'D');

    if ($rechargeDate >= $monthStart && $rechargeDate <= $monthEnd) {
        $total += $rechargeAmount;
    }

    $checkDate = $rechargeDate->add($step);
    $safety = 0;
    while ($checkDate <= $monthEnd && $safety++ < 100) {
        if ($checkDate >= $monthStart) {
            $total += $rechargeAmount;
        }
        $checkDate = $checkDate->add($step);
    }

    $checkDate = $rechargeDate->sub($step);
    $safety = 0;
    while ($checkDate >= $monthStart && $safety++ < 100) {
        if ($checkDate <= $monthEnd) {
            $total += $rechargeAmount;
        }
        $checkDate = $checkDate->sub($step);
    }

    return $total;
}

/**
 * Calculate monthly equivalent of recharge (for planning).
 */
function getRechargeMonthlyEquivalent(float $amount, int $intervalDays): float {
    if ($intervalDays <= 0) return 0;
    return round(($amount / $intervalDays) * 30.44, 2);
}

/**
 * Calculate recurring expenses for a month (uses cached active recurring list).
 */
function calculateRecurringExpenses(int $userId, int $year, int $month): float {
    $expenses = getActiveRecurringExpenses($userId);

    $total = 0.0;
    foreach ($expenses as $exp) {
        switch ($exp['frequency']) {
            case 'monthly':
                $total += (float)$exp['amount'];
                break;
            case 'quarterly':
                $startMonth = (int)date('n', strtotime($exp['start_date']));
                if (($month - $startMonth) % 3 === 0 || $month === $startMonth) {
                    $total += (float)$exp['amount'];
                }
                break;
            case 'yearly':
                $startMonth = (int)date('n', strtotime($exp['start_date']));
                if ($month === $startMonth) {
                    $total += (float)$exp['amount'];
                }
                break;
            case 'weekly':
                $total += (float)$exp['amount'] * 4;
                break;
            case 'daily':
                $daysInMonth = cal_days_in_month(CAL_GREGORIAN, $month, $year);
                $total += (float)$exp['amount'] * $daysInMonth;
                break;
        }
    }

    return $total;
}

/**
 * Calculate monthly EMI total using index-friendly date comparison and cached active loans.
 */
function calculateMonthlyEMI(int $userId, int $year, int $month): float {
    $loans = getActiveLoans($userId);
    if (empty($loans)) {
        return 0.0;
    }
    $lastDay = getMonthDateRange($year, $month)['last_day'];
    $total = 0.0;
    foreach ($loans as $loan) {
        if ($loan['start_date'] <= $lastDay) {
            $total += (float)$loan['emi_amount'];
        }
    }
    return $total;
}

/**
 * Calculate EMI using standard reducing-balance formula:
 * EMI = P * r * (1+r)^n / ((1+r)^n - 1)
 */
function calculateEMI(float $principal, float $annualRate, int $tenureMonths): array {
    if ($tenureMonths <= 0 || $principal <= 0) {
        return ['emi' => 0, 'total_interest' => 0, 'total_payable' => 0];
    }

    if ($annualRate <= 0) {
        $emi = $principal / $tenureMonths;
        return [
            'emi' => round($emi, 2),
            'total_interest' => 0,
            'total_payable' => $principal
        ];
    }

    $r = ($annualRate / 100) / 12;
    $n = $tenureMonths;

    $pow = pow(1 + $r, $n);
    $emi = $principal * $r * $pow / ($pow - 1);

    $totalPayable = $emi * $n;
    $totalInterest = $totalPayable - $principal;

    return [
        'emi' => round($emi, 2),
        'total_interest' => round($totalInterest, 2),
        'total_payable' => round($totalPayable, 2)
    ];
}

/**
 * Generate complete EMI amortization schedule.
 */
function generateEMISchedule(float $principal, float $annualRate, int $tenureMonths, string $startDate): array {
    $emiData = calculateEMI($principal, $annualRate, $tenureMonths);
    $emi = $emiData['emi'];
    $r = ($annualRate / 100) / 12;

    $schedule = [];
    $balance = $principal;
    $date = new DateTime($startDate);

    for ($i = 1; $i <= $tenureMonths; $i++) {
        $interestComponent = round($balance * $r, 2);
        $principalComponent = round($emi - $interestComponent, 2);

        if ($i === $tenureMonths) {
            $principalComponent = round($balance, 2);
            $emi = $principalComponent + $interestComponent;
        }

        $balance -= $principalComponent;
        if ($balance < 0) $balance = 0;

        $schedule[] = [
            'month' => $i,
            'date' => $date->format('Y-m-d'),
            'month_name' => $date->format('M Y'),
            'opening_balance' => round($balance + $principalComponent, 2),
            'emi' => round($emi, 2),
            'principal' => $principalComponent,
            'interest' => $interestComponent,
            'closing_balance' => round($balance, 2)
        ];

        $date->modify('+1 month');
    }

    return [
        'summary' => $emiData,
        'schedule' => $schedule
    ];
}

/**
 * Calculate Financial Health Score (0-100).
 * Accepts optional precomputed current-month data & goal/friend summaries to avoid duplicate queries.
 */
function calculateFinancialHealth(
    int $userId,
    ?array $currentMonthly = null,
    ?array $friendSummary = null
): array {
    $db = getDB();
    $settings = getUserSettings($userId);
    $salary = (float)$settings['salary'];

    $currentYear = (int)date('Y');
    $currentMonth = (int)date('n');

    $monthly = $currentMonthly ?? getMonthlyFinancialRecord($userId, $currentYear, $currentMonth);

    $scores = [];

    // 1. Savings Rate (30 points)
    $savingsRate = $monthly['savings_rate'];
    $savingsScore = min(30, max(0, ($savingsRate / 40) * 30));
    $scores['savings_rate'] = [
        'score' => round($savingsScore, 1),
        'max' => 30,
        'value' => $savingsRate . '%',
        'label' => 'Savings Rate'
    ];

    // 2. Expense Ratio (20 points)
    $expenseRatio = ($salary > 0) ? ($monthly['total_expenses'] / $salary) * 100 : 100;
    $expenseScore = max(0, 20 - ($expenseRatio / 100 * 20));
    $scores['expense_ratio'] = [
        'score' => round($expenseScore, 1),
        'max' => 20,
        'value' => round($expenseRatio, 1) . '%',
        'label' => 'Expense Control'
    ];

    // 3. EMI Burden (20 points)
    $emiBurden = ($salary > 0) ? ($monthly['emi_total'] / $salary) * 100 : 0;
    $emiScore = max(0, 20 - ($emiBurden / 50 * 20));
    $scores['emi_burden'] = [
        'score' => round($emiScore, 1),
        'max' => 20,
        'value' => round($emiBurden, 1) . '%',
        'label' => 'EMI Burden'
    ];

    // 4. Cash Reserve (15 points)
    $avgExpenses = $monthly['total_expenses'];
    $targetReserve = $avgExpenses * 3;
    $totalCash = (float)$settings['current_cash'] + (float)$settings['bank_balance'] + (float)$settings['upi_balance'];
    $cashScore = ($targetReserve > 0) ? min(15, ($totalCash / $targetReserve) * 15) : 15;
    $scores['cash_reserve'] = [
        'score' => round($cashScore, 1),
        'max' => 15,
        'value' => formatINR($totalCash),
        'label' => 'Cash Reserve'
    ];

    // 5. Goal Progress (10 points) — reuse goal projections cache if available
    $goalProjections = getGoalProjections($userId);
    $savedSum = 0.0;
    $targetSum = 0.0;
    foreach ($goalProjections as $g) {
        $savedSum += (float)$g['saved_amount'];
        $targetSum += (float)$g['target_amount'];
    }
    $goalProgress = ($targetSum > 0) ? ($savedSum / $targetSum) * 100 : 0;
    $goalScore = min(10, ($goalProgress / 100) * 10);
    $scores['goal_progress'] = [
        'score' => round($goalScore, 1),
        'max' => 10,
        'value' => round($goalProgress, 1) . '%',
        'label' => 'Goal Progress'
    ];

    // 6. Outstanding Money (5 points) — reuse friend summary cache
    $friendData = $friendSummary ?? getFriendMoneySummary($userId);
    $outstanding = max(0.0, (float)$friendData['total_outstanding']);
    $outstandingRatio = ($salary > 0) ? ($outstanding / $salary) * 100 : 0;
    $outstandingScore = max(0, 5 - ($outstandingRatio / 30 * 5));
    $scores['outstanding_money'] = [
        'score' => round($outstandingScore, 1),
        'max' => 5,
        'value' => formatINR($outstanding),
        'label' => 'Friend Receivables'
    ];

    $totalScore = array_sum(array_column($scores, 'score'));
    $totalScore = min(100, max(0, round($totalScore)));

    $status = 'Critical';
    $statusColor = '#DC2626';
    if ($totalScore >= 80) { $status = 'Excellent'; $statusColor = '#059669'; }
    elseif ($totalScore >= 60) { $status = 'Good'; $statusColor = '#0284C7'; }
    elseif ($totalScore >= 40) { $status = 'Fair'; $statusColor = '#D97706'; }
    elseif ($totalScore >= 20) { $status = 'Poor'; $statusColor = '#EA580C'; }

    return [
        'score' => $totalScore,
        'status' => $status,
        'status_color' => $statusColor,
        'factors' => $scores,
        'monthly' => $monthly
    ];
}

/**
 * Get friend money summary (cached per request).
 */
function getFriendMoneySummary(int $userId): array {
    if (isset($GLOBALS['__finance_cache'][$userId]['friend_summary'])) {
        return $GLOBALS['__finance_cache'][$userId]['friend_summary'];
    }

    $db = getDB();
    $stmt = $db->prepare(
        "SELECT f.id, f.name, f.phone, f.notes,
                COALESCE(SUM(CASE WHEN ft.type = 'given' THEN ft.amount ELSE 0 END), 0) AS total_given,
                COALESCE(SUM(CASE WHEN ft.type IN ('repaid','received') THEN ft.amount ELSE 0 END), 0) AS total_repaid
         FROM friends f
         LEFT JOIN friend_transactions ft ON f.id = ft.friend_id
         WHERE f.user_id = ?
         GROUP BY f.id, f.name, f.phone, f.notes
         ORDER BY f.name"
    );
    $stmt->execute([$userId]);
    $friends = $stmt->fetchAll();

    $totalGiven = 0.0;
    $totalRepaid = 0.0;

    foreach ($friends as &$friend) {
        $friend['remaining'] = (float)$friend['total_given'] - (float)$friend['total_repaid'];
        $friend['status'] = 'pending';
        if ($friend['remaining'] <= 0) $friend['status'] = 'repaid';
        elseif ((float)$friend['total_repaid'] > 0) $friend['status'] = 'partial';

        $totalGiven += (float)$friend['total_given'];
        $totalRepaid += (float)$friend['total_repaid'];
    }
    unset($friend);

    $summary = [
        'friends' => $friends,
        'total_given' => $totalGiven,
        'total_repaid' => $totalRepaid,
        'total_outstanding' => $totalGiven - $totalRepaid
    ];
    $GLOBALS['__finance_cache'][$userId]['friend_summary'] = $summary;
    return $summary;
}

/**
 * Get goal projections (cached per request).
 */
function getGoalProjections(int $userId): array {
    if (isset($GLOBALS['__finance_cache'][$userId]['goals'])) {
        return $GLOBALS['__finance_cache'][$userId]['goals'];
    }

    $db = getDB();
    $stmt = $db->prepare(
        "SELECT id, name, target_amount, saved_amount, monthly_contribution, target_date, priority, status, icon, color, notes
         FROM financial_goals WHERE user_id = ? AND status = 'active' ORDER BY priority DESC, target_amount ASC"
    );
    $stmt->execute([$userId]);
    $goals = $stmt->fetchAll();

    $projections = [];
    foreach ($goals as $goal) {
        $remaining = max(0.0, (float)$goal['target_amount'] - (float)$goal['saved_amount']);
        $monthlyContribution = (float)$goal['monthly_contribution'];
        $percentage = calcPercentage((float)$goal['saved_amount'], (float)$goal['target_amount']);

        $monthsRequired = ($monthlyContribution > 0 && $remaining > 0) ? (int)ceil($remaining / $monthlyContribution) : 0;
        $estimatedDate = ($remaining <= 0)
            ? 'Goal Reached'
            : (($monthsRequired > 0) ? date('F Y', strtotime("+{$monthsRequired} months")) : 'Not set');

        $requiredMonthly = 0;
        if ($goal['target_date'] && $remaining > 0) {
            $now = new DateTime();
            $target = new DateTime($goal['target_date']);
            $diff = $target->diff($now);
            $monthsLeft = max(1, (int)$diff->m + ($diff->y * 12));
            if ($target > $now) {
                $requiredMonthly = (int)ceil($remaining / $monthsLeft);
            }
        }

        $projections[] = [
            'id' => (int)$goal['id'],
            'name' => $goal['name'],
            'target_amount' => (float)$goal['target_amount'],
            'saved_amount' => (float)$goal['saved_amount'],
            'remaining' => $remaining,
            'percentage' => $percentage,
            'monthly_contribution' => $monthlyContribution,
            'months_required' => $monthsRequired,
            'estimated_date' => $estimatedDate,
            'required_monthly' => $requiredMonthly,
            'weekly_savings' => round($monthlyContribution / 4.33, 2),
            'daily_savings' => round($monthlyContribution / 30.44, 2),
            'priority' => $goal['priority'],
            'status' => $goal['status'],
            'icon' => $goal['icon'],
            'color' => $goal['color'],
            'target_date' => $goal['target_date'],
            'notes' => $goal['notes'] ?? ''
        ];
    }

    $GLOBALS['__finance_cache'][$userId]['goals'] = $projections;
    return $projections;
}

/**
 * Generate 12-month forward financial forecast.
 */
function generateForecast(int $userId, int $months = 12, ?array $currentMonthly = null): array {
    $settings = getUserSettings($userId);
    $salary = (float)$settings['salary'];

    $currentYear = (int)date('Y');
    $currentMonth = (int)date('n');

    $current = $currentMonthly ?? getMonthlyFinancialRecord($userId, $currentYear, $currentMonth);

    $forecast = [];
    $balance = $current['closing_balance'];

    for ($i = 1; $i <= $months; $i++) {
        $futureMonth = $currentMonth + $i;
        $futureYear = $currentYear;
        while ($futureMonth > 12) {
            $futureMonth -= 12;
            $futureYear++;
        }

        $workingDays = getWorkingDays($futureYear, $futureMonth, $settings);
        $travelExpense = $workingDays * (float)$settings['daily_travel_cost'];

        $estimatedExpenses = $travelExpense + $current['recurring_expense'] +
                             $current['personal_expense'] + $current['emi_total'];

        $estimatedSavings = $salary - $estimatedExpenses;
        $balance += $estimatedSavings;

        $forecast[] = [
            'month' => $futureMonth,
            'year' => $futureYear,
            'month_name' => getMonthName($futureMonth) . ' ' . $futureYear,
            'working_days' => $workingDays,
            'income' => $salary,
            'expenses' => round($estimatedExpenses, 2),
            'savings' => round($estimatedSavings, 2),
            'balance' => round($balance, 2)
        ];
    }

    return $forecast;
}

/**
 * Get dashboard notifications/alerts (reuses cached queries).
 */
function generateAlerts(int $userId): array {
    $settings = getUserSettings($userId);
    $alerts = [];

    if ($settings['next_recharge_date']) {
        $nextRecharge = new DateTime($settings['next_recharge_date']);
        $today = new DateTime();
        $daysRemaining = (int)$today->diff($nextRecharge)->format('%r%a');

        if ($daysRemaining <= 7 && $daysRemaining >= 0) {
            $alerts[] = [
                'type' => 'warning',
                'icon' => 'fa-mobile-alt',
                'title' => 'Recharge Due Soon',
                'message' => "Mobile recharge (" . formatINR((float)$settings['recharge_amount']) . ") is due in {$daysRemaining} day(s).",
                'action' => 'settings.php'
            ];
        } elseif ($daysRemaining < 0) {
            $alerts[] = [
                'type' => 'danger',
                'icon' => 'fa-exclamation-triangle',
                'title' => 'Recharge Overdue',
                'message' => "Mobile recharge was due " . abs($daysRemaining) . " day(s) ago.",
                'action' => 'settings.php'
            ];
        }
    }

    $loans = getActiveLoans($userId);
    foreach ($loans as $loan) {
        $alerts[] = [
            'type' => 'info',
            'icon' => 'fa-credit-card',
            'title' => 'EMI Active: ' . $loan['loan_name'],
            'message' => "Monthly EMI for " . $loan['loan_name'] . " is " . formatINR((float)$loan['emi_amount']) . ".",
            'action' => 'emi.php'
        ];
    }

    $goals = getGoalProjections($userId);
    foreach ($goals as $goal) {
        if ($goal['percentage'] >= 75 && $goal['percentage'] < 100) {
            $alerts[] = [
                'type' => 'success',
                'icon' => 'fa-trophy',
                'title' => $goal['name'] . ' Almost Complete',
                'message' => $goal['name'] . " is {$goal['percentage']}% funded (" . formatINR($goal['remaining']) . " left).",
                'action' => 'goals.php'
            ];
        }
    }

    $friendSummary = getFriendMoneySummary($userId);
    if ($friendSummary['total_outstanding'] > 0) {
        $alerts[] = [
            'type' => 'info',
            'icon' => 'fa-users',
            'title' => 'Outstanding Friend Loans',
            'message' => formatINR($friendSummary['total_outstanding']) . " is outstanding from friends.",
            'action' => 'friends.php'
        ];
    }

    return $alerts;
}
