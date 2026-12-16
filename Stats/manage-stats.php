<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

$adminDir = '/' . trim((string)__TYPECHO_ADMIN_DIR__, '/');
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/common.php';
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/header.php';
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/menu.php';

if (!$user->pass('administrator')) {
    throw new Typecho_Widget_Exception(_t('禁止访问'), 403);
}

require_once __DIR__ . '/Service.php';

$range = isset($_GET['range']) ? trim((string)$_GET['range']) : 'week';
if (!in_array($range, ['today', 'week', 'month', 'all'], true)) {
    $range = 'week';
}

$rangeLabels = ['today' => '今日', 'week' => '最近7天', 'month' => '最近30天', 'all' => '全部'];

$summary = MiraiCore_Stats_Service::getSummary();
$daily = MiraiCore_Stats_Service::getDailyTrend(30);
$monthly = MiraiCore_Stats_Service::getMonthlyTrend(12);
$rankings = MiraiCore_Stats_Service::getRankings($range);

$options = Typecho_Widget::widget('Widget_Options');
$config = json_encode([
    'api' => Typecho_Common::url('/action/mirai-stats', $options->index),
    'clearToken' => $security->getToken('mirai-stats-clear'),
    'daily' => $daily,
    'monthly' => $monthly
]);
?>
<div class="main">
    <div class="body container">
        <div class="row typecho-page-title">
            <div class="col-mb-12">
                <h2>阅读统计</h2>
            </div>
        </div>

        <div class="row">
            <div class="col-mb-12" role="main">
                <div class="typecho-list-operate clearfix">
                    <div class="operate" style="float: right;">
                        <button type="button" class="btn btn-s" onclick="location.reload();">刷新</button>
                        <select id="mirai-stats-clear-days" class="btn btn-s" style="margin-right: 5px;">
                            <option value="30">清理30天前</option>
                            <option value="90">清理90天前</option>
                            <option value="180">清理180天前</option>
                            <option value="365" selected>清理365天前</option>
                            <option value="0">清理全部</option>
                        </select>
                        <button type="button" class="btn btn-s btn-warn" id="mirai-stats-clear-btn">清理数据</button>
                    </div>
                </div>

                <div style="margin-bottom: 20px; display: flex; flex-wrap: wrap; gap: 12px;">
                    <div style="flex: 1; min-width: 160px; max-width: calc(20% - 10px);">
                        <div style="background: #4e73df; color: white; padding: 20px 15px; border-radius: 6px; text-align: center;">
                            <div style="font-size: 12px; opacity: 0.85; margin-bottom: 8px;">今日阅读</div>
                            <div style="font-size: 32px; font-weight: bold; line-height: 1;"><?php echo number_format($summary['today']); ?></div>
                        </div>
                    </div>
                    <div style="flex: 1; min-width: 160px; max-width: calc(20% - 10px);">
                        <div style="background: #858796; color: white; padding: 20px 15px; border-radius: 6px; text-align: center;">
                            <div style="font-size: 12px; opacity: 0.85; margin-bottom: 8px;">昨日阅读</div>
                            <div style="font-size: 32px; font-weight: bold; line-height: 1;"><?php echo number_format($summary['yesterday']); ?></div>
                        </div>
                    </div>
                    <div style="flex: 1; min-width: 160px; max-width: calc(20% - 10px);">
                        <div style="background: #1cc88a; color: white; padding: 20px 15px; border-radius: 6px; text-align: center;">
                            <div style="font-size: 12px; opacity: 0.85; margin-bottom: 8px;">最近7天</div>
                            <div style="font-size: 32px; font-weight: bold; line-height: 1;"><?php echo number_format($summary['week']); ?></div>
                        </div>
                    </div>
                    <div style="flex: 1; min-width: 160px; max-width: calc(20% - 10px);">
                        <div style="background: #36b9cc; color: white; padding: 20px 15px; border-radius: 6px; text-align: center;">
                            <div style="font-size: 12px; opacity: 0.85; margin-bottom: 8px;">最近30天</div>
                            <div style="font-size: 32px; font-weight: bold; line-height: 1;"><?php echo number_format($summary['month']); ?></div>
                        </div>
                    </div>
                    <div style="flex: 1; min-width: 160px; max-width: calc(20% - 10px);">
                        <div style="background: #f6c23e; color: white; padding: 20px 15px; border-radius: 6px; text-align: center;">
                            <div style="font-size: 12px; opacity: 0.85; margin-bottom: 8px;">累计阅读</div>
                            <div style="font-size: 32px; font-weight: bold; line-height: 1;"><?php echo number_format($summary['total']); ?></div>
                        </div>
                    </div>
                </div>

                <div style="margin-bottom: 20px; display: flex; flex-wrap: wrap; gap: 12px;">
                    <div style="flex: 1; min-width: 300px;">
                        <div class="typecho-table-wrap" style="padding: 15px;">
                            <h4 style="margin: 0 0 15px;">最近30天趋势</h4>
                            <div style="height: 260px; position: relative;">
                                <canvas id="mirai-stats-daily-chart"></canvas>
                            </div>
                        </div>
                    </div>
                    <div style="flex: 1; min-width: 300px;">
                        <div class="typecho-table-wrap" style="padding: 15px;">
                            <h4 style="margin: 0 0 15px;">最近12个月趋势</h4>
                            <div style="height: 260px; position: relative;">
                                <canvas id="mirai-stats-monthly-chart"></canvas>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="typecho-table-wrap">
                    <div style="margin-bottom: 15px;">
                        <h4 style="display: inline-block; margin: 0;">文章阅读排行 TOP10</h4>
                        <form method="get" style="float: right;">
                            <input type="hidden" name="panel" value="MiraiCore/Stats/manage-stats.php">
                            <select name="range" class="btn btn-s" onchange="this.form.submit()">
                                <?php foreach ($rangeLabels as $key => $label): ?>
                                <option value="<?php echo $key; ?>" <?php echo $range === $key ? 'selected' : ''; ?>><?php echo $label; ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-s btn-primary">筛选</button>
                        </form>
                    </div>

                    <table class="typecho-list-table">
                        <thead>
                            <tr>
                                <th width="60">排名</th>
                                <th>文章标题</th>
                                <th width="120">阅读量（<?php echo $rangeLabels[$range]; ?>）</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($rankings)): ?>
                                <?php $index = 1; ?>
                                <?php foreach ($rankings as $item): ?>
                                    <?php $permalink = Typecho_Router::url('post', ['cid' => $item['cid'], 'slug' => urlencode($item['slug'])], $options->index); ?>
                                <tr>
                                    <td><?php echo $index++; ?></td>
                                    <td>
                                        <a href="<?php echo htmlspecialchars($permalink); ?>" target="_blank" title="<?php echo htmlspecialchars($item['title']); ?>">
                                            <?php echo htmlspecialchars(mb_strlen($item['title']) > 40 ? mb_substr($item['title'], 0, 40) . '...' : $item['title']); ?>
                                        </a>
                                    </td>
                                    <td><?php echo number_format((int)$item['total_views']); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="3" style="text-align: center; color: #999; padding: 30px;">
                                        暂无阅读数据
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script type="application/json" id="mirai-stats-config"><?php echo $config; ?></script>
<script src="<?php echo Typecho_Common::url('/usr/plugins/MiraiCore/assets/js/chart.umd.min.js', $options->siteUrl); ?>"></script>
<script src="<?php echo Typecho_Common::url('/usr/plugins/MiraiCore/assets/js/stats-admin.js', $options->siteUrl); ?>"></script>

<?php include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/copyright.php'; ?>
<?php include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/footer.php'; ?>