<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class MiraiCore_Stats_Service
{
    const RETENTION_DAYS = 365;
    const RATE_LIMIT_PER_IP_PER_DAY = 300;

    private static $ensured = false;

    public static function ensureSchema()
    {
        if (self::$ensured) {
            return;
        }
        $db = Typecho_Db::get();
        $p = $db->getPrefix();
        $viewsTable = $p . 'mirai_stats_views';
        $exists = $db->fetchRow($db->query("SHOW TABLES LIKE '" . $viewsTable . "'"));
        if (empty($exists)) {
            $db->query("DROP TABLE IF EXISTS `{$p}mirai_stats_data`");
            $db->query("DROP TABLE IF EXISTS `{$p}mirai_stats_seen`");
        }
        $db->query("CREATE TABLE IF NOT EXISTS `{$p}mirai_stats_views` (
            `id` bigint(11) unsigned NOT NULL AUTO_INCREMENT,
            `cid` int(11) unsigned NOT NULL,
            `visitor_hash` varchar(32) NOT NULL,
            `ip_hash` varchar(32) NOT NULL,
            `date` date NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `date_cid_visitor` (`date`, `cid`, `visitor_hash`),
            KEY `idx_date` (`date`),
            KEY `idx_cid` (`cid`),
            KEY `idx_ip` (`ip_hash`, `date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$ensured = true;
    }

    public static function recordView($cid, $ip, $ua)
    {
        $cid = (int)$cid;
        if ($cid <= 0) {
            return false;
        }

        require_once __DIR__ . '/../Crawler/Detect.php';
        try {
            if ((new MiraiCore_Crawler_Detect())->isCrawler()) {
                return false;
            }
        } catch (Exception $e) {
        }

        try {
            self::ensureSchema();
            $db = Typecho_Db::get();
            $p = $db->getPrefix();

            $row = $db->fetchRow($db->select('cid')->from('table.contents')->where('cid = ?', $cid)->where('type = ?', 'post'));
            if (!$row) {
                return false;
            }

            $date = date('Y-m-d');
            $ipHash = md5((string)$ip);
            $visitorHash = md5((string)$ip . '|' . (string)$ua);

            $recent = $db->fetchRow($db->select('COUNT(*) AS cnt')->from($p . 'mirai_stats_views')->where('ip_hash = ?', $ipHash)->where('date = ?', $date));
            if ((int)($recent['cnt'] ?? 0) >= self::RATE_LIMIT_PER_IP_PER_DAY) {
                return false;
            }

            $seen = $db->fetchRow($db->select('id')->from($p . 'mirai_stats_views')->where('date = ?', $date)->where('cid = ?', $cid)->where('visitor_hash = ?', $visitorHash));
            if ($seen) {
                return true;
            }

            try {
                $db->query($db->insert($p . 'mirai_stats_views')->rows([
                    'cid' => $cid,
                    'visitor_hash' => $visitorHash,
                    'ip_hash' => $ipHash,
                    'date' => $date
                ]));
            } catch (Exception $e) {
                return true;
            }

            self::cleanup();
            return true;
        } catch (Exception $e) {
            return false;
        }
    }

    public static function renderBeacon($archive)
    {
        if (!is_object($archive) || !method_exists($archive, 'is') || !$archive->is('post')) {
            return;
        }
        try {
            $options = Typecho_Widget::widget('Widget_Options');
            $security = Typecho_Widget::widget('Widget_Security');
            $api = Typecho_Common::url('/action/mirai-stats', $options->index);
            $js = defined('__TYPECHO_PLUGIN_URL__')
                ? __TYPECHO_PLUGIN_URL__ . '/MiraiCore/assets/js/stats.js'
                : '/usr/plugins/MiraiCore/assets/js/stats.js';
            $cid = (int)$archive->cid;
            $token = $security->getToken('mirai-stats');
            echo '<script src="' . htmlspecialchars($js) . '" data-cid="' . $cid . '" data-api="' . htmlspecialchars($api) . '" data-token="' . htmlspecialchars($token) . '" defer></script>';
        } catch (Exception $e) {
        }
    }

    public static function getSummary()
    {
        try {
            self::ensureSchema();
            $db = Typecho_Db::get();
            $t = $db->getPrefix() . 'mirai_stats_views';
            $today = date('Y-m-d');
            $yesterday = date('Y-m-d', strtotime('-1 day'));
            $weekStart = date('Y-m-d', strtotime('-6 days'));
            $monthStart = date('Y-m-d', strtotime('-29 days'));
            $row = $db->fetchRow($db->query("SELECT
                COUNT(CASE WHEN `date` = '$today' THEN 1 END) AS today,
                COUNT(CASE WHEN `date` = '$yesterday' THEN 1 END) AS yesterday,
                COUNT(CASE WHEN `date` >= '$weekStart' THEN 1 END) AS week,
                COUNT(CASE WHEN `date` >= '$monthStart' THEN 1 END) AS month,
                COUNT(*) AS total
                FROM `$t`"));
            $summary = ['today' => 0, 'yesterday' => 0, 'week' => 0, 'month' => 0, 'total' => 0];
            foreach ($summary as $k => $v) {
                $summary[$k] = isset($row[$k]) ? (int)$row[$k] : 0;
            }
            return $summary;
        } catch (Exception $e) {
            return ['today' => 0, 'yesterday' => 0, 'week' => 0, 'month' => 0, 'total' => 0];
        }
    }

    public static function getDailyTrend($days = 30)
    {
        try {
            self::ensureSchema();
            $days = max(1, (int)$days);
            $db = Typecho_Db::get();
            $t = $db->getPrefix() . 'mirai_stats_views';
            $start = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
            $end = date('Y-m-d');

            $map = [];
            for ($i = $days - 1; $i >= 0; $i--) {
                $map[date('Y-m-d', strtotime("-$i days"))] = 0;
            }

            $rows = $db->fetchAll($db->query("SELECT `date`, COUNT(*) AS total_views FROM `$t` WHERE `date` >= '$start' AND `date` <= '$end' GROUP BY `date`"));
            foreach ($rows as $row) {
                if (isset($map[$row['date']])) {
                    $map[$row['date']] = (int)$row['total_views'];
                }
            }

            $labels = [];
            $data = [];
            foreach ($map as $d => $v) {
                $labels[] = date('m-d', strtotime($d));
                $data[] = $v;
            }
            return ['labels' => $labels, 'data' => $data];
        } catch (Exception $e) {
            return ['labels' => [], 'data' => []];
        }
    }

    public static function getMonthlyTrend($months = 12)
    {
        try {
            self::ensureSchema();
            $months = max(1, (int)$months);
            $db = Typecho_Db::get();
            $t = $db->getPrefix() . 'mirai_stats_views';
            $start = date('Y-m-01', strtotime('-' . ($months - 1) . ' months'));
            $end = date('Y-m-d');

            $map = [];
            for ($i = $months - 1; $i >= 0; $i--) {
                $map[date('Y-m', strtotime("-$i months"))] = 0;
            }

            $rows = $db->fetchAll($db->query("SELECT DATE_FORMAT(`date`, '%Y-%m') AS m, COUNT(*) AS total_views FROM `$t` WHERE `date` >= '$start' AND `date` <= '$end' GROUP BY m"));
            foreach ($rows as $row) {
                if (isset($map[$row['m']])) {
                    $map[$row['m']] = (int)$row['total_views'];
                }
            }

            return ['labels' => array_keys($map), 'data' => array_values($map)];
        } catch (Exception $e) {
            return ['labels' => [], 'data' => []];
        }
    }

    public static function getRankings($range = 'week')
    {
        try {
            self::ensureSchema();
            $db = Typecho_Db::get();
            $p = $db->getPrefix();
            $t = $p . 'mirai_stats_views';
            $today = date('Y-m-d');

            switch ($range) {
                case 'today':
                    $where = " AND v.`date` = '$today'";
                    break;
                case 'week':
                    $where = " AND v.`date` >= '" . date('Y-m-d', strtotime('-6 days')) . "'";
                    break;
                case 'month':
                    $where = " AND v.`date` >= '" . date('Y-m-d', strtotime('-29 days')) . "'";
                    break;
                case 'all':
                default:
                    $where = '';
            }

            $sql = "SELECT v.cid, c.title, c.slug, COUNT(*) AS total_views
                FROM `$t` v
                INNER JOIN `{$p}contents` c ON c.cid = v.cid
                WHERE 1=1$where
                GROUP BY v.cid, c.title, c.slug
                ORDER BY total_views DESC
                LIMIT 10";
            return $db->fetchAll($db->query($sql));
        } catch (Exception $e) {
            return [];
        }
    }

    public static function clearOldRecords($days = self::RETENTION_DAYS)
    {
        try {
            self::ensureSchema();
            $db = Typecho_Db::get();
            $t = $db->getPrefix() . 'mirai_stats_views';

            if ($days === 0) {
                $row = $db->fetchRow($db->query("SELECT COUNT(*) AS cnt FROM `$t`"));
                $count = (int)($row['cnt'] ?? 0);
                if ($count > 0) {
                    $db->query("DELETE FROM `$t`");
                }
                return $count;
            }

            $cutoff = date('Y-m-d', strtotime('-' . max(1, (int)$days) . ' days'));
            $row = $db->fetchRow($db->query("SELECT COUNT(*) AS cnt FROM `$t` WHERE `date` < '$cutoff'"));
            $count = (int)($row['cnt'] ?? 0);
            if ($count > 0) {
                $db->query("DELETE FROM `$t` WHERE `date` < '$cutoff'");
            }
            return $count;
        } catch (Exception $e) {
            return 0;
        }
    }

    private static function cleanup()
    {
        if (mt_rand(1, 100) !== 1) {
            return;
        }
        try {
            $db = Typecho_Db::get();
            $t = $db->getPrefix() . 'mirai_stats_views';
            $cutoff = date('Y-m-d', strtotime('-' . self::RETENTION_DAYS . ' days'));
            $db->query("DELETE FROM `$t` WHERE `date` < '$cutoff'");
        } catch (Exception $e) {
        }
    }
}
