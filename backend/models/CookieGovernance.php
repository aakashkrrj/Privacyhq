<?php
namespace Backend\Models;

use Backend\Core\SchemaHelper;
use Backend\Core\TenantContext;

require_once __DIR__ . '/../core/SchemaHelper.php';
require_once __DIR__ . '/../core/TenantContext.php';

class CookieGovernance {
    private $pdo;

    public function __construct(\PDO $pdo = null) {
        if ($pdo) {
            $this->pdo = $pdo;
        } else {
            global $pdo;
            $this->pdo = $pdo;
        }
    }

    // 1. Dashboard Metrics & Analytics
    public function getDashboardMetrics(?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasCookieTenant = SchemaHelper::hasColumn($this->pdo, 'cookies', 'tenant_id');
        $hasCatTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_categories', 'tenant_id');
        $hasScanTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_scans', 'tenant_id');
        $hasLogTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_consent_logs', 'tenant_id');

        // Basic Counts
        $sql = "
            SELECT 
                COUNT(*) as total_cookies,
                SUM(IF(party_type = 'first_party', 1, 0)) as first_party,
                SUM(IF(party_type = 'third_party', 1, 0)) as third_party,
                SUM(IF(status = 'awaiting_review', 1, 0)) as awaiting_review,
                SUM(IF(status = 'active', 1, 0)) as active_count,
                SUM(IF(risk_level = 'high', 1, 0)) as high_risk,
                SUM(IF(risk_level = 'medium', 1, 0)) as medium_risk,
                SUM(IF(risk_level = 'low', 1, 0)) as low_risk
            FROM cookies
            WHERE deleted_at IS NULL" . ($hasCookieTenant ? " AND tenant_id = ?" : "") . "
        ";
        $stmtCounts = $this->pdo->prepare($sql);
        $stmtCounts->execute($hasCookieTenant ? [$tid] : []);
        $counts = $stmtCounts->fetch(\PDO::FETCH_ASSOC) ?: [];

        $total = (int)($counts['total_cookies'] ?? 0);
        $active = (int)($counts['active_count'] ?? 0);
        $compliancePct = $total > 0 ? round(($active / $total) * 100, 1) . '%' : '100%';

        // Category Breakdown
        $catParams = [];
        $catSql = "
            SELECT c.name as cat_name, COUNT(ck.id) as cookie_count
            FROM cookie_categories c
            LEFT JOIN cookies ck ON ck.category_id = c.id AND ck.deleted_at IS NULL" . ($hasCookieTenant ? " AND ck.tenant_id = ?" : "") . "
            " . ($hasCatTenant ? "WHERE (c.tenant_id IS NULL OR c.tenant_id = ?)" : "") . "
            GROUP BY c.id, c.name
        ";
        if ($hasCookieTenant) $catParams[] = $tid;
        if ($hasCatTenant) $catParams[] = $tid;
        $stmtCats = $this->pdo->prepare($catSql);
        $stmtCats->execute($catParams);
        $catRows = $stmtCats->fetchAll(\PDO::FETCH_ASSOC);

        $categories = [
            'Necessary' => 0,
            'Analytics' => 0,
            'Marketing' => 0,
            'Preferences' => 0,
            'Unclassified' => 0
        ];
        foreach ($catRows as $cr) {
            $categories[$cr['cat_name']] = (int)$cr['cookie_count'];
        }

        // Recent Scan Summary
        $scanSql = "SELECT * FROM cookie_scans" . ($hasScanTenant ? " WHERE tenant_id = ?" : "") . " ORDER BY id DESC LIMIT 1";
        $stmtScan = $this->pdo->prepare($scanSql);
        $stmtScan->execute($hasScanTenant ? [$tid] : []);
        $recentScan = $stmtScan->fetch(\PDO::FETCH_ASSOC);
        if (!$recentScan) {
            $recentScan = [
                'domain' => 'privacyhq.com',
                'status' => 'completed',
                'cookies_found' => $total,
                'last_scan_at' => date('Y-m-d H:i:s')
            ];
        }

        // Opt-In Rate from Consent Logs
        $consentSql = "
            SELECT 
                COUNT(*) as total_consents,
                SUM(IF(consent_choice IN ('accept_all', 'custom'), 1, 0)) as opt_ins
            FROM cookie_consent_logs" . ($hasLogTenant ? " WHERE tenant_id = ?" : "") . "
        ";
        $stmtConsent = $this->pdo->prepare($consentSql);
        $stmtConsent->execute($hasLogTenant ? [$tid] : []);
        $consentData = $stmtConsent->fetch(\PDO::FETCH_ASSOC) ?: [];
        $totalConsents = (int)($consentData['total_consents'] ?? 0);
        $optIns = (int)($consentData['opt_ins'] ?? 0);
        $optInRate = $totalConsents > 0 ? round(($optIns / $totalConsents) * 100, 1) . '%' : '100%';

        // Recently Detected Cookies (Latest 5)
        $recentCookiesSql = "
            SELECT ck.*, c.name as category_name
            FROM cookies ck
            LEFT JOIN cookie_categories c ON ck.category_id = c.id
            WHERE ck.deleted_at IS NULL" . ($hasCookieTenant ? " AND ck.tenant_id = ?" : "") . "
            ORDER BY ck.id DESC LIMIT 5
        ";
        $stmtRecent = $this->pdo->prepare($recentCookiesSql);
        $stmtRecent->execute($hasCookieTenant ? [$tid] : []);
        $recentCookies = $stmtRecent->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'metrics' => [
                'total_cookies' => $total,
                'first_party' => (int)($counts['first_party'] ?? 0),
                'third_party' => (int)($counts['third_party'] ?? 0),
                'awaiting_review' => (int)($counts['awaiting_review'] ?? 0),
                'compliance_pct' => $compliancePct,
                'opt_in_rate' => $optInRate
            ],
            'categories' => $categories,
            'risk_summary' => [
                'high' => (int)($counts['high_risk'] ?? 0),
                'medium' => (int)($counts['medium_risk'] ?? 0),
                'low' => (int)($counts['low_risk'] ?? 0)
            ],
            'recent_scan' => $recentScan,
            'recent_cookies' => $recentCookies
        ];
    }

    public function getPlaceholderDataset() {
        return [
            'metrics' => [
                'total_cookies' => 148,
                'uncategorized' => 8,
                'opt_in_rate' => '82.4%',
                'configured_banners' => '3 Domains'
            ],
            'categories' => [
                'Necessary' => 42,
                'Analytics' => 28,
                'Preferences' => 18,
                'Advertising' => 12
            ],
            'recent_scan' => [
                'domain' => 'privacyhq.com',
                'status' => 'Completed',
                'cookies_found' => 148,
                'last_scan' => 'Today 11:45 AM'
            ],
            'inventory' => [
                [
                    'name' => '_ga',
                    'domain' => 'example.com',
                    'category' => 'Analytics',
                    'type' => 'First-Party',
                    'duration' => '2 Years'
                ],
                [
                    'name' => '_fbp',
                    'domain' => 'example.com',
                    'category' => 'Advertising',
                    'type' => 'Third-Party',
                    'duration' => '90 Days'
                ]
            ]
        ];
    }

    // 2. Cookies Listing, Search, Filter, Sort & Pagination
    public function getCookies($search = '', $category = '', $partyType = '', $status = '', $riskLevel = '', $provider = '', $sortBy = 'id', $sortOrder = 'DESC', $limit = 10, $offset = 0, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasCookieTenant = SchemaHelper::hasColumn($this->pdo, 'cookies', 'tenant_id');
        $whereClauses = ["ck.deleted_at IS NULL"];
        $params = [];

        if ($hasCookieTenant) {
            $whereClauses[] = "ck.tenant_id = ?";
            $params[] = $tid;
        }

        if (!empty($search)) {
            $whereClauses[] = "(ck.name LIKE ? OR ck.domain LIKE ? OR ck.provider LIKE ? OR ck.purpose LIKE ?)";
            $s = "%$search%";
            $params = array_merge($params, [$s, $s, $s, $s]);
        }
        if (!empty($category)) {
            if (is_numeric($category)) {
                $whereClauses[] = "ck.category_id = ?";
                $params[] = (int)$category;
            } else {
                $whereClauses[] = "c.name = ?";
                $params[] = $category;
            }
        }
        if (!empty($partyType)) {
            $whereClauses[] = "ck.party_type = ?";
            $params[] = $partyType;
        }
        if (!empty($status)) {
            $whereClauses[] = "ck.status = ?";
            $params[] = $status;
        }
        if (!empty($riskLevel)) {
            $whereClauses[] = "ck.risk_level = ?";
            $params[] = $riskLevel;
        }
        if (!empty($provider)) {
            $whereClauses[] = "ck.provider LIKE ?";
            $params[] = "%$provider%";
        }

        $whereSql = "WHERE " . implode(" AND ", $whereClauses);

        // Count Total
        $countSql = "SELECT COUNT(*) FROM cookies ck LEFT JOIN cookie_categories c ON ck.category_id = c.id $whereSql";
        $stmtCount = $this->pdo->prepare($countSql);
        $stmtCount->execute($params);
        $total = (int)$stmtCount->fetchColumn();

        // Allowed Sorts
        $allowedSort = ['id', 'name', 'domain', 'party_type', 'risk_level', 'status', 'created_at'];
        $sortCol = in_array($sortBy, $allowedSort) ? "ck.$sortBy" : "ck.id";
        $sortDir = strtoupper($sortOrder) === 'ASC' ? 'ASC' : 'DESC';

        $sql = "
            SELECT ck.*, c.name as category_name, c.is_necessary
            FROM cookies ck
            LEFT JOIN cookie_categories c ON ck.category_id = c.id
            $whereSql
            ORDER BY $sortCol $sortDir
            LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return ['total' => $total, 'items' => $items];
    }

    public function getCookieById($id, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasCookieTenant = SchemaHelper::hasColumn($this->pdo, 'cookies', 'tenant_id');
        $stmt = $this->pdo->prepare("
            SELECT ck.*, c.name as category_name 
            FROM cookies ck 
            LEFT JOIN cookie_categories c ON ck.category_id = c.id 
            WHERE ck.id = ? AND ck.deleted_at IS NULL" . ($hasCookieTenant ? " AND ck.tenant_id = ?" : "") . "
            LIMIT 1
        ");
        $stmt->execute($hasCookieTenant ? [$id, $tid] : [$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function createCookie($name, $domain, $categoryId, $provider, $partyType = 'first_party', $riskLevel = 'low', $purpose = null, $retention = 'Session', $status = 'awaiting_review', ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasCookieTenant = SchemaHelper::hasColumn($this->pdo, 'cookies', 'tenant_id');

        if ($categoryId) {
            $hasCatTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_categories', 'tenant_id');
            $chkCat = $this->pdo->prepare("SELECT id FROM cookie_categories WHERE id = ?" . ($hasCatTenant ? " AND (tenant_id IS NULL OR tenant_id = ?)" : "") . " LIMIT 1");
            $chkCat->execute($hasCatTenant ? [(int)$categoryId, $tid] : [(int)$categoryId]);
            if (!$chkCat->fetchColumn()) {
                throw new \Exception("Invalid or unauthorized cookie category.");
            }
        }

        // Prevent duplicate cookie name + domain within tenant
        $check = $this->pdo->prepare("SELECT id FROM cookies WHERE name = ? AND domain = ? AND deleted_at IS NULL" . ($hasCookieTenant ? " AND tenant_id = ?" : "") . " LIMIT 1");
        $check->execute($hasCookieTenant ? [$name, $domain, $tid] : [$name, $domain]);
        if ($check->fetchColumn()) {
            throw new \Exception("A cookie with name '{$name}' on domain '{$domain}' already exists.");
        }

        if ($hasCookieTenant) {
            $stmt = $this->pdo->prepare("
                INSERT INTO cookies (tenant_id, name, domain, category_id, provider, party_type, risk_level, purpose, retention, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$tid, $name, $domain, $categoryId ?: null, $provider ?: $domain, $partyType, $riskLevel, $purpose, $retention ?: 'Session', $status]);
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO cookies (name, domain, category_id, provider, party_type, risk_level, purpose, retention, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$name, $domain, $categoryId ?: null, $provider ?: $domain, $partyType, $riskLevel, $purpose, $retention ?: 'Session', $status]);
        }
        return $this->pdo->lastInsertId();
    }

    public function updateCookie($id, $name, $domain, $categoryId, $provider, $partyType, $riskLevel, $purpose, $retention, $status, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasCookieTenant = SchemaHelper::hasColumn($this->pdo, 'cookies', 'tenant_id');

        if ($categoryId) {
            $hasCatTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_categories', 'tenant_id');
            $chkCat = $this->pdo->prepare("SELECT id FROM cookie_categories WHERE id = ?" . ($hasCatTenant ? " AND (tenant_id IS NULL OR tenant_id = ?)" : "") . " LIMIT 1");
            $chkCat->execute($hasCatTenant ? [(int)$categoryId, $tid] : [(int)$categoryId]);
            if (!$chkCat->fetchColumn()) {
                throw new \Exception("Invalid or unauthorized cookie category.");
            }
        }

        $check = $this->pdo->prepare("SELECT id FROM cookies WHERE name = ? AND domain = ? AND id != ? AND deleted_at IS NULL" . ($hasCookieTenant ? " AND tenant_id = ?" : "") . " LIMIT 1");
        $check->execute($hasCookieTenant ? [$name, $domain, $id, $tid] : [$name, $domain, $id]);
        if ($check->fetchColumn()) {
            throw new \Exception("Another cookie with name '{$name}' on domain '{$domain}' already exists.");
        }

        $stmt = $this->pdo->prepare("
            UPDATE cookies 
            SET name = ?, domain = ?, category_id = ?, provider = ?, party_type = ?, risk_level = ?, purpose = ?, retention = ?, status = ?, updated_at = NOW()
            WHERE id = ? AND deleted_at IS NULL" . ($hasCookieTenant ? " AND tenant_id = ?" : "") . "
        ");
        return $stmt->execute($hasCookieTenant
            ? [$name, $domain, $categoryId ?: null, $provider, $partyType, $riskLevel, $purpose, $retention, $status, $id, $tid]
            : [$name, $domain, $categoryId ?: null, $provider, $partyType, $riskLevel, $purpose, $retention, $status, $id]);
    }

    public function deleteCookie($id, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasCookieTenant = SchemaHelper::hasColumn($this->pdo, 'cookies', 'tenant_id');
        $stmt = $this->pdo->prepare("UPDATE cookies SET deleted_at = NOW() WHERE id = ?" . ($hasCookieTenant ? " AND tenant_id = ?" : ""));
        return $stmt->execute($hasCookieTenant ? [$id, $tid] : [$id]);
    }

    // 3. Cookie Categories CRUD & Reassignment (Hybrid: tenant_id IS NULL = system baseline 1..5)
    public function getCategories(?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasCatTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_categories', 'tenant_id');
        $hasCookieTenant = SchemaHelper::hasColumn($this->pdo, 'cookies', 'tenant_id');
        $params = [];
        $sql = "
            SELECT c.*, COUNT(ck.id) as cookie_count
            FROM cookie_categories c
            LEFT JOIN cookies ck ON ck.category_id = c.id AND ck.deleted_at IS NULL" . ($hasCookieTenant ? " AND ck.tenant_id = ?" : "") . "
            " . ($hasCatTenant ? "WHERE (c.tenant_id IS NULL OR c.tenant_id = ?)" : "") . "
            GROUP BY c.id
            ORDER BY c.id ASC
        ";
        if ($hasCookieTenant) $params[] = $tid;
        if ($hasCatTenant) $params[] = $tid;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function createCategory($name, $description = null, $isNecessary = 0, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasCatTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_categories', 'tenant_id');
        $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $name)));

        $check = $this->pdo->prepare("SELECT id FROM cookie_categories WHERE (name = ? OR slug = ?)" . ($hasCatTenant ? " AND (tenant_id IS NULL OR tenant_id = ?)" : "") . " LIMIT 1");
        $check->execute($hasCatTenant ? [$name, $slug, $tid] : [$name, $slug]);
        if ($check->fetchColumn()) {
            throw new \Exception("Category '{$name}' already exists.");
        }

        if ($hasCatTenant) {
            $stmt = $this->pdo->prepare("INSERT INTO cookie_categories (tenant_id, name, slug, description, is_necessary) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$tid, $name, $slug, $description, $isNecessary ? 1 : 0]);
        } else {
            $stmt = $this->pdo->prepare("INSERT INTO cookie_categories (name, slug, description, is_necessary) VALUES (?, ?, ?, ?)");
            $stmt->execute([$name, $slug, $description, $isNecessary ? 1 : 0]);
        }
        return $this->pdo->lastInsertId();
    }

    public function updateCategory($id, $name, $description = null, $isNecessary = 0, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasCatTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_categories', 'tenant_id');

        if ($hasCatTenant) {
            $chkOwner = $this->pdo->prepare("SELECT tenant_id FROM cookie_categories WHERE id = ? LIMIT 1");
            $chkOwner->execute([$id]);
            $row = $chkOwner->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                throw new \Exception("Cookie category not found.");
            }
            if ($row['tenant_id'] === null) {
                throw new \Exception("System baseline cookie categories cannot be modified.");
            }
            if ((int)$row['tenant_id'] !== $tid) {
                throw new \Exception("Access denied for this cookie category.");
            }
        }

        $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $name)));
        $check = $this->pdo->prepare("SELECT id FROM cookie_categories WHERE (name = ? OR slug = ?) AND id != ?" . ($hasCatTenant ? " AND (tenant_id IS NULL OR tenant_id = ?)" : "") . " LIMIT 1");
        $check->execute($hasCatTenant ? [$name, $slug, $id, $tid] : [$name, $slug, $id]);
        if ($check->fetchColumn()) {
            throw new \Exception("Category '{$name}' already exists.");
        }

        $stmt = $this->pdo->prepare("UPDATE cookie_categories SET name = ?, slug = ?, description = ?, is_necessary = ? WHERE id = ?" . ($hasCatTenant ? " AND tenant_id = ?" : ""));
        return $stmt->execute($hasCatTenant ? [$name, $slug, $description, $isNecessary ? 1 : 0, $id, $tid] : [$name, $slug, $description, $isNecessary ? 1 : 0, $id]);
    }

    public function deleteCategory($id, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasCatTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_categories', 'tenant_id');
        $hasCookieTenant = SchemaHelper::hasColumn($this->pdo, 'cookies', 'tenant_id');

        if ($hasCatTenant) {
            $chkOwner = $this->pdo->prepare("SELECT tenant_id, is_necessary FROM cookie_categories WHERE id = ? LIMIT 1");
            $chkOwner->execute([$id]);
            $row = $chkOwner->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                throw new \Exception("Cookie category not found.");
            }
            if ($row['tenant_id'] === null) {
                throw new \Exception("System baseline cookie categories cannot be deleted.");
            }
            if ((int)$row['tenant_id'] !== $tid) {
                throw new \Exception("Access denied for this cookie category.");
            }
        }

        // Reassign existing tenant cookies to Unclassified (id = 5) before deleting
        $unclassified = $this->pdo->query("SELECT id FROM cookie_categories WHERE name = 'Unclassified' LIMIT 1")->fetchColumn();
        $unclassifiedId = $unclassified ?: 5;

        $reassign = $this->pdo->prepare("UPDATE cookies SET category_id = ? WHERE category_id = ?" . ($hasCookieTenant ? " AND tenant_id = ?" : ""));
        $reassign->execute($hasCookieTenant ? [$unclassifiedId, $id, $tid] : [$unclassifiedId, $id]);

        $stmt = $this->pdo->prepare("DELETE FROM cookie_categories WHERE id = ? AND is_necessary = 0" . ($hasCatTenant ? " AND tenant_id = ?" : ""));
        return $stmt->execute($hasCatTenant ? [$id, $tid] : [$id]);
    }

    public function reassignCookiesCategory($cookieIds, $targetCategoryId, ?int $tenantId = null) {
        if (empty($cookieIds)) return false;
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasCookieTenant = SchemaHelper::hasColumn($this->pdo, 'cookies', 'tenant_id');
        $hasCatTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_categories', 'tenant_id');

        $chkCat = $this->pdo->prepare("SELECT id FROM cookie_categories WHERE id = ?" . ($hasCatTenant ? " AND (tenant_id IS NULL OR tenant_id = ?)" : "") . " LIMIT 1");
        $chkCat->execute($hasCatTenant ? [(int)$targetCategoryId, $tid] : [(int)$targetCategoryId]);
        if (!$chkCat->fetchColumn()) {
            throw new \Exception("Target cookie category not found for active tenant.");
        }

        $ids = array_values(array_filter(array_map('intval', (array)$cookieIds), static fn($v) => $v > 0));
        if (empty($ids)) return false;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([(int)$targetCategoryId], $ids);
        if ($hasCookieTenant) {
            $params[] = $tid;
        }
        $stmt = $this->pdo->prepare("UPDATE cookies SET category_id = ?, updated_at = NOW() WHERE id IN ({$placeholders}) AND deleted_at IS NULL" . ($hasCookieTenant ? " AND tenant_id = ?" : ""));
        return $stmt->execute($params);
    }

    // 4. Scanner Simulation & State Machine
    public function getLatestScan($domain = 'privacyhq.com', ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasScanTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_scans', 'tenant_id');
        $stmt = $this->pdo->prepare("SELECT * FROM cookie_scans WHERE domain = ?" . ($hasScanTenant ? " AND tenant_id = ?" : "") . " ORDER BY id DESC LIMIT 1");
        $stmt->execute($hasScanTenant ? [$domain, $tid] : [$domain]);
        $scan = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$scan) {
            if ($hasScanTenant) {
                $stmtInit = $this->pdo->prepare("INSERT INTO cookie_scans (tenant_id, domain, status, progress_percentage, pages_scanned, cookies_found, time_taken_seconds, last_scan_at, next_scan_at) VALUES (?, ?, 'completed', 100, 48, 7, 12, NOW(), NOW() + INTERVAL 7 DAY)");
                $stmtInit->execute([$tid, $domain]);
                $stmt->execute([$domain, $tid]);
            } else {
                $stmtInit = $this->pdo->prepare("INSERT INTO cookie_scans (domain, status, progress_percentage, pages_scanned, cookies_found, time_taken_seconds, last_scan_at, next_scan_at) VALUES (?, 'completed', 100, 48, 7, 12, NOW(), NOW() + INTERVAL 7 DAY)");
                $stmtInit->execute([$domain]);
                $stmt->execute([$domain]);
            }
            $scan = $stmt->fetch(\PDO::FETCH_ASSOC);
        }

        return $scan;
    }

    public function updateScanStatus($scanId, $status, $progress = null, $pagesScanned = null, $cookiesFound = null, $timeTaken = null, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasScanTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_scans', 'tenant_id');
        $fields = ["status = ?"];
        $params = [$status];

        if ($progress !== null) {
            $fields[] = "progress_percentage = ?";
            $params[] = (int)$progress;
        }
        if ($pagesScanned !== null) {
            $fields[] = "pages_scanned = ?";
            $params[] = (int)$pagesScanned;
        }
        if ($cookiesFound !== null) {
            $fields[] = "cookies_found = ?";
            $params[] = (int)$cookiesFound;
        }
        if ($timeTaken !== null) {
            $fields[] = "time_taken_seconds = ?";
            $params[] = (int)$timeTaken;
        }
        if ($status === 'completed') {
            $fields[] = "last_scan_at = NOW()";
            $fields[] = "next_scan_at = NOW() + INTERVAL 7 DAY";
        }

        $fields[] = "updated_at = NOW()";
        $params[] = $scanId;
        if ($hasScanTenant) {
            $params[] = $tid;
        }

        $sql = "UPDATE cookie_scans SET " . implode(", ", $fields) . " WHERE id = ?" . ($hasScanTenant ? " AND tenant_id = ?" : "");
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute($params);
    }

    // 5. Consent Banner Config & Consent Logs
    public function getBannerConfig($domain = 'privacyhq.com', ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasBannerTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_banner_configs', 'tenant_id');
        $stmt = $this->pdo->prepare("SELECT * FROM cookie_banner_configs WHERE domain = ?" . ($hasBannerTenant ? " AND tenant_id = ?" : "") . " LIMIT 1");
        $stmt->execute($hasBannerTenant ? [$domain, $tid] : [$domain]);
        $cfg = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$cfg) {
            if ($hasBannerTenant) {
                $this->pdo->prepare("
                    INSERT INTO cookie_banner_configs (tenant_id, domain, banner_title, banner_text, position, theme, primary_color, background_color, text_color, privacy_policy_url, cookie_policy_url, is_active)
                    VALUES (?, ?, 'We Value Your Privacy', 'We use cookies to enhance your browsing experience, serve personalized content, and analyze our web traffic. By clicking Accept All, you consent to our use of cookies.', 'bottom', 'light', '#4F46E5', '#FFFFFF', '#1F2937', '/privacy-policy.php', '/cookie-policy.php', 1)
                ")->execute([$tid, $domain]);
                $stmt->execute([$domain, $tid]);
            } else {
                $this->pdo->prepare("
                    INSERT INTO cookie_banner_configs (domain, banner_title, banner_text, position, theme, primary_color, background_color, text_color, privacy_policy_url, cookie_policy_url, is_active)
                    VALUES (?, 'We Value Your Privacy', 'We use cookies to enhance your browsing experience, serve personalized content, and analyze our web traffic. By clicking Accept All, you consent to our use of cookies.', 'bottom', 'light', '#4F46E5', '#FFFFFF', '#1F2937', '/privacy-policy.php', '/cookie-policy.php', 1)
                ")->execute([$domain]);
                $stmt->execute([$domain]);
            }
            $cfg = $stmt->fetch(\PDO::FETCH_ASSOC);
        }

        return $cfg;
    }

    public function updateBannerConfig($domain, $title, $text, $position, $theme, $primaryColor, $bgColor, $textColor, $privacyUrl, $cookieUrl, $isActive = 1, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasBannerTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_banner_configs', 'tenant_id');
        if ($hasBannerTenant) {
            $stmt = $this->pdo->prepare("
                INSERT INTO cookie_banner_configs (tenant_id, domain, banner_title, banner_text, position, theme, primary_color, background_color, text_color, privacy_policy_url, cookie_policy_url, is_active, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    banner_title = VALUES(banner_title),
                    banner_text = VALUES(banner_text),
                    position = VALUES(position),
                    theme = VALUES(theme),
                    primary_color = VALUES(primary_color),
                    background_color = VALUES(background_color),
                    text_color = VALUES(text_color),
                    privacy_policy_url = VALUES(privacy_policy_url),
                    cookie_policy_url = VALUES(cookie_policy_url),
                    is_active = VALUES(is_active),
                    updated_at = NOW()
            ");
            return $stmt->execute([$tid, $domain, $title, $text, $position, $theme, $primaryColor, $bgColor, $textColor, $privacyUrl, $cookieUrl, $isActive ? 1 : 0]);
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO cookie_banner_configs (domain, banner_title, banner_text, position, theme, primary_color, background_color, text_color, privacy_policy_url, cookie_policy_url, is_active, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                banner_title = VALUES(banner_title),
                banner_text = VALUES(banner_text),
                position = VALUES(position),
                theme = VALUES(theme),
                primary_color = VALUES(primary_color),
                background_color = VALUES(background_color),
                text_color = VALUES(text_color),
                privacy_policy_url = VALUES(privacy_policy_url),
                cookie_policy_url = VALUES(cookie_policy_url),
                is_active = VALUES(is_active),
                updated_at = NOW()
        ");
        return $stmt->execute([$domain, $title, $text, $position, $theme, $primaryColor, $bgColor, $textColor, $privacyUrl, $cookieUrl, $isActive ? 1 : 0]);
    }

    public function logConsent($userId, $ipAddress, $userAgent, $consentChoice, $categoriesAccepted = [], ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasLogTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_consent_logs', 'tenant_id');
        $catsJson = is_array($categoriesAccepted) ? json_encode($categoriesAccepted) : $categoriesAccepted;
        if ($hasLogTenant) {
            $stmt = $this->pdo->prepare("
                INSERT INTO cookie_consent_logs (tenant_id, user_id, ip_address, user_agent, consent_choice, categories_accepted, consent_version, created_at)
                VALUES (?, ?, ?, ?, ?, ?, 'v1.0', NOW())
            ");
            return $stmt->execute([$tid, $userId ?: null, $ipAddress, $userAgent, $consentChoice, $catsJson]);
        }
        $stmt = $this->pdo->prepare("
            INSERT INTO cookie_consent_logs (user_id, ip_address, user_agent, consent_choice, categories_accepted, consent_version, created_at)
            VALUES (?, ?, ?, ?, ?, 'v1.0', NOW())
        ");
        return $stmt->execute([$userId ?: null, $ipAddress, $userAgent, $consentChoice, $catsJson]);
    }

    public function getConsentLogs($userId = null, $limit = 20, ?int $tenantId = null) {
        $tid = TenantContext::getCurrentTenantId($tenantId);
        $hasLogTenant = SchemaHelper::hasColumn($this->pdo, 'cookie_consent_logs', 'tenant_id');
        $where = [];
        $params = [];
        if ($hasLogTenant) {
            $where[] = "tenant_id = ?";
            $params[] = $tid;
        }
        if ($userId) {
            $where[] = "user_id = ?";
            $params[] = (int)$userId;
        }
        $whereSql = !empty($where) ? ("WHERE " . implode(" AND ", $where)) : "";
        $stmt = $this->pdo->prepare("SELECT * FROM cookie_consent_logs {$whereSql} ORDER BY id DESC LIMIT " . (int)$limit);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
