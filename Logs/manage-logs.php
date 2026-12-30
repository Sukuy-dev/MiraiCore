<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

$adminDir = '/' . trim((string)__TYPECHO_ADMIN_DIR__, '/');
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/common.php';
if (!$user->pass('administrator')) {
    throw new Typecho_Widget_Exception(_t('禁止访问'), 403);
}
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/header.php';
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/menu.php';

require_once __DIR__ . '/Service.php';
MiraiCore_Logs_Service::ensureSchema();

$filters = [
    'source' => isset($_GET['source']) ? trim((string)$_GET['source']) : '',
    'level' => isset($_GET['level']) ? trim((string)$_GET['level']) : '',
    'status' => isset($_GET['status']) ? trim((string)$_GET['status']) : '',
    'errors_only' => (isset($_GET['errors_only']) && $_GET['errors_only'] === '1') ? 1 : 0,
    'method' => isset($_GET['method']) ? strtoupper(trim((string)$_GET['method'])) : '',
    'module' => isset($_GET['module']) ? trim((string)$_GET['module']) : '',
    'action' => isset($_GET['action_name']) ? trim((string)$_GET['action_name']) : '',
    'uid' => isset($_GET['uid']) ? trim((string)$_GET['uid']) : '',
    'ip' => isset($_GET['ip']) ? trim((string)$_GET['ip']) : '',
    'date_from' => isset($_GET['date_from']) ? trim((string)$_GET['date_from']) : '',
    'date_to' => isset($_GET['date_to']) ? trim((string)$_GET['date_to']) : '',
    'only_write' => (isset($_GET['only_write']) && $_GET['only_write'] === '1') ? 1 : 0,
    'keyword' => isset($_GET['keyword']) ? trim((string)$_GET['keyword']) : '',
];
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 30;
if (!in_array($perPage, [20, 30, 50, 100], true)) {
    $perPage = 30;
}

$hasActiveFilter = false;
$hasAdvancedFilter = false;
foreach ($filters as $fk => $fv) {
    if ($fv !== '' && $fv !== 0) {
        $hasActiveFilter = true;
        if (in_array($fk, ['method', 'module', 'action', 'uid', 'ip', 'date_from', 'date_to', 'status'], true)) {
            $hasAdvancedFilter = true;
        }
    }
}

$stats = MiraiCore_Logs_Service::getStats();
$analytics = MiraiCore_Logs_Service::getAnalytics(7);
$filterOptions = MiraiCore_Logs_Service::getFilterOptions();
$listResult = MiraiCore_Logs_Service::getList(array_merge($filters, [
    'page' => $page,
    'per_page' => $perPage,
]));

$list = $listResult['data'];
$total = $listResult['total'];
$totalPages = $listResult['total_pages'];
$page = $listResult['page'];

$sourceLabels = MiraiCore_Logs_Service::getSourceLabels();
$levelLabels = MiraiCore_Logs_Service::getLevelLabels();
$statusLabels = MiraiCore_Logs_Service::getStatusLabels();
$moduleLabels = MiraiCore_Logs_Service::getModuleLabels();
$actionLabels = MiraiCore_Logs_Service::getActionLabels();
$methodLabels = MiraiCore_Logs_Service::getMethodLabels();
$targetTypeLabels = MiraiCore_Logs_Service::getTargetTypeLabels();
$userGroupLabels = MiraiCore_Logs_Service::getUserGroupLabels();
$todayStr = MiraiCore_Logs_Service::formatTime(time(), 'Y-m-d');

$options = Typecho_Widget::widget('Widget_Options');
$security = Typecho_Widget::widget('Widget_Security');
$actionUrl = Typecho_Common::url('/action/mirai-logs', $options->index);
$panelUrl = $options->adminUrl('extending.php?panel=' . urlencode(MiraiCore_Logs_Service::PANEL_FILE), true);
$csrfToken = $security->getToken('mirai-logs-manage');
$chartJsUrl = (defined('__TYPECHO_PLUGIN_URL__') ? __TYPECHO_PLUGIN_URL__ : '/usr/plugins') . '/MiraiCore/assets/js/chart.umd.min.js';

$activeQuick = 'all';
if ($filters['only_write']) {
    $activeQuick = 'write';
} elseif ($filters['errors_only']) {
    $activeQuick = 'failed';
} elseif ($filters['source'] === 'admin') {
    $activeQuick = 'admin';
} elseif ($filters['source'] === 'theme_admin') {
    $activeQuick = 'theme_admin';
} elseif ($filters['source'] === 'user_center') {
    $activeQuick = 'user_center';
} elseif ($filters['source'] === 'payment') {
    $activeQuick = 'payment';
} elseif ($filters['status'] === 'failed') {
    $activeQuick = 'failed';
}

$jsConfig = json_encode([
    'actionUrl' => $actionUrl,
    'token' => $csrfToken,
    'filters' => [
        'source' => $filters['source'],
        'level' => $filters['level'],
        'status' => $filters['status'],
        'errors_only' => $filters['errors_only'] ? '1' : '0',
        'method' => $filters['method'],
        'module' => $filters['module'],
        'action_name' => $filters['action'],
        'uid' => $filters['uid'],
        'ip' => $filters['ip'],
        'date_from' => $filters['date_from'],
        'date_to' => $filters['date_to'],
        'only_write' => $filters['only_write'] ? '1' : '0',
        'keyword' => $filters['keyword'],
    ],
    'total' => $total,
    'analytics' => $analytics,
    'sourceLabels' => $sourceLabels,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<style>
/* 作用域严格限定在 .mirai-logs-page，彻底避免被 Typecho 原生样式及 mirai.css 的 table-layout/nowrap 破坏 */
.main .body.container.mirai-logs-container{max-width:1380px;width:100%;box-sizing:border-box;padding-left:20px;padding-right:20px}
.mirai-logs-page{color:#1e293b;font-size:13px;box-sizing:border-box}
.mirai-logs-page *{box-sizing:border-box}

/* 顶部标题栏 */
.ml-header{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap;margin:12px 0 18px}
.ml-header-title{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.ml-header-title h2{margin:0;font-size:22px;font-weight:700;color:#0f172a;line-height:1.2}
.ml-header-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}

/* 通用按钮 */
.ml-btn{display:inline-flex;align-items:center;justify-content:center;gap:5px;height:32px;padding:0 12px;border-radius:6px;border:1px solid #cbd5e1;background:#fff;color:#334155;font-size:12px;font-weight:500;cursor:pointer;text-decoration:none;transition:all .15s;white-space:nowrap;line-height:1}
.ml-btn:hover{background:#f8fafc;border-color:#94a3b8;color:#0f172a;text-decoration:none}
.ml-btn:disabled{opacity:.5;cursor:not-allowed}
.ml-btn-primary{background:#2563eb;border-color:#2563eb;color:#fff}
.ml-btn-primary:hover{background:#1d4ed8;border-color:#1d4ed8;color:#fff}
.ml-btn-danger{background:#fff;border-color:#fca5a5;color:#dc2626}
.ml-btn-danger:hover{background:#fef2f2;border-color:#dc2626;color:#b91c1c}
.ml-btn-warn{background:#dc2626;border-color:#dc2626;color:#fff}
.ml-btn-warn:hover{background:#b91c1c;border-color:#b91c1c;color:#fff}
.ml-btn-xs{height:26px;padding:0 9px;font-size:11px;border-radius:5px}

/* KPI 卡片 */
.ml-kpi-grid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:12px;margin-bottom:16px}
.ml-kpi{position:relative;display:flex;flex-direction:column;gap:6px;padding:14px 16px;background:#fff;border:1px solid #e2e8f0;border-radius:10px;text-decoration:none;color:inherit;overflow:hidden;transition:transform .15s,box-shadow .15s,border-color .15s}
.ml-kpi::before{content:'';position:absolute;left:0;top:0;bottom:0;width:4px;background:var(--kpi-color,#2563eb)}
.ml-kpi:hover{transform:translateY(-1px);border-color:var(--kpi-color,#2563eb);box-shadow:0 6px 18px rgba(15,23,42,.06);text-decoration:none}
.ml-kpi-top{display:flex;justify-content:space-between;align-items:center;font-size:12px;color:#64748b}
.ml-kpi-val{font-size:24px;font-weight:700;color:#0f172a;line-height:1.1;font-variant-numeric:tabular-nums}
.ml-kpi-sub{font-size:11px;color:#94a3b8}

/* 图表区 */
.ml-charts{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(0,.95fr) minmax(0,1.05fr);gap:12px;margin-bottom:16px}
.ml-charts.is-collapsed{display:none}
.ml-chart-card{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:14px 16px;min-width:0}
.ml-chart-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px}
.ml-chart-head h3{margin:0;font-size:13px;font-weight:600;color:#0f172a}
.ml-chart-head span{font-size:11px;color:#94a3b8}
.ml-chart-box{position:relative;height:200px;width:100%}

/* 主卡片 */
.ml-card{background:#fff;border:1px solid #e2e8f0;border-radius:10px;box-shadow:0 1px 3px rgba(15,23,42,.03);overflow:hidden}

/* 快捷筛选标签 */
.ml-quickbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding:12px 16px;border-bottom:1px solid #f1f5f9;background:#f8fafc}
.ml-pills{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.ml-pill{display:inline-flex;align-items:center;gap:5px;padding:5px 11px;border-radius:999px;font-size:12px;color:#475569;background:#fff;border:1px solid #e2e8f0;text-decoration:none;transition:all .15s}
.ml-pill:hover{border-color:#93c5fd;color:#1d4ed8;text-decoration:none}
.ml-pill.is-active{background:#2563eb;border-color:#2563eb;color:#fff;font-weight:600}
.ml-pill-num{font-size:11px;opacity:.78;font-variant-numeric:tabular-nums}

/* 搜索与筛选 */
.ml-filter-bar{padding:12px 16px;border-bottom:1px solid #f1f5f9;background:#fff}
.ml-search-row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.ml-input,.ml-select{height:32px;padding:0 10px;border:1px solid #cbd5e1;border-radius:6px;font-size:12px;color:#1e293b;background:#fff;outline:none;transition:border-color .15s,box-shadow .15s}
.ml-input:focus,.ml-select:focus{border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.12)}
.ml-search-input{flex:1;min-width:220px}
.ml-adv-grid{display:none;grid-template-columns:repeat(6,minmax(0,1fr));gap:10px;margin-top:12px;padding-top:12px;border-top:1px dashed #e2e8f0}
.ml-adv-grid.is-open{display:grid}
.ml-field{display:flex;flex-direction:column;gap:4px;min-width:0}
.ml-field label{font-size:11px;color:#64748b;font-weight:500}
.ml-field .ml-input,.ml-field .ml-select{width:100%}

/* 工具栏 */
.ml-toolbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding:10px 16px;border-bottom:1px solid #e2e8f0;background:#fff}
.ml-toolbar-group{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.ml-count{font-size:12px;color:#64748b}
.ml-count strong{color:#0f172a}

/* 表格 —— 彻底修复压缩与重叠 */
.ml-table-scroll{width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
table.ml-table{width:100%;min-width:980px;border-collapse:collapse;table-layout:fixed;margin:0;background:#fff}
table.ml-table thead th{padding:11px 10px;background:#f8fafc;border-bottom:1px solid #e2e8f0;font-size:12px;font-weight:600;color:#475569;text-align:left;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
table.ml-table tbody td{padding:12px 10px;border-bottom:1px solid #f1f5f9;vertical-align:top;font-size:12px;line-height:1.5;color:#1e293b;white-space:normal !important;overflow:hidden;word-break:break-word;overflow-wrap:anywhere}
table.ml-table tbody tr:last-child td{border-bottom:none}
table.ml-table tbody tr:hover{background:#f8fafc}
table.ml-table tbody tr.is-error-row{background:#fffafa}
table.ml-table tbody tr.is-error-row:hover{background:#fef2f2}
.ml-col-check{text-align:center!important;padding-left:6px!important;padding-right:6px!important}
.ml-cell-id{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:11px;font-weight:600;color:#64748b}
.ml-cell-time{color:#0f172a;font-size:12px;font-variant-numeric:tabular-nums;margin-top:2px;white-space:nowrap}
.ml-cell-sub{color:#64748b;font-size:11px;margin-top:3px;line-height:1.45}
.ml-msg{font-weight:600;color:#0f172a;line-height:1.5;word-break:break-word;overflow-wrap:anywhere}
.ml-target{display:inline-flex;align-items:center;margin-left:6px;padding:1px 6px;border-radius:4px;font-size:10px;font-weight:600;background:#f1f5f9;color:#475569;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;vertical-align:middle}
.ml-ops{display:flex;gap:6px;flex-wrap:nowrap;align-items:center}
.ml-empty{text-align:center!important;padding:56px 20px!important;color:#94a3b8;font-size:13px}

/* 徽章 */
.ml-badge{display:inline-flex;align-items:center;padding:2px 7px;border-radius:5px;font-size:11px;font-weight:600;line-height:1.4;white-space:nowrap}
.ml-badge-row{display:flex;gap:4px;flex-wrap:wrap;margin-top:4px}
.ml-src-admin{background:#dbeafe;color:#1e40af}
.ml-src-theme_admin{background:#ede9fe;color:#5b21b6}
.ml-src-user_center{background:#dcfce7;color:#166534}
.ml-src-theme{background:#f1f5f9;color:#334155}
.ml-src-payment{background:#fef3c7;color:#92400e}
.ml-src-plugin{background:#fce7f3;color:#9d174d}
.ml-st-success{background:#dcfce7;color:#15803d}
.ml-st-failed{background:#fee2e2;color:#b91c1c}
.ml-st-warning{background:#fef3c7;color:#b45309}
.ml-http-ok{color:#15803d;font-weight:600}
.ml-http-redir{color:#0369a1;font-weight:600}
.ml-http-err{color:#dc2626;font-weight:600}
.ml-user-name{font-weight:600;color:#0f172a}
.ml-mod-name{font-weight:600;color:#1e293b}
.ml-act-name{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:11px;color:#64748b;margin-top:2px}

.ml-mobile-check-all{display:none}

/* 分页 */
.ml-pager{padding:14px 16px;border-top:1px solid #e2e8f0;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;background:#fff}
.ml-pager .typecho-pager{margin:0}

/* 详情弹窗 */
.ml-modal{display:none;position:fixed;inset:0;z-index:10060}
.ml-modal.is-open{display:block}
.ml-modal-mask{position:absolute;inset:0;background:rgba(15,23,42,.52);backdrop-filter:blur(2px)}
.ml-modal-panel{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:94%;max-width:900px;max-height:88vh;background:#fff;border-radius:12px;display:flex;flex-direction:column;box-shadow:0 24px 60px rgba(15,23,42,.26);overflow:hidden}
.ml-modal-head{padding:14px 20px;background:#f8fafc;border-bottom:1px solid #e2e8f0;display:flex;align-items:center;justify-content:space-between;gap:12px}
.ml-modal-head h3{margin:0;font-size:15px;font-weight:700;color:#0f172a}
.ml-modal-close{border:none;background:transparent;font-size:22px;line-height:1;cursor:pointer;color:#64748b;padding:2px 8px;border-radius:6px}
.ml-modal-close:hover{background:#e2e8f0;color:#0f172a}
.ml-modal-tabs{display:flex;gap:4px;padding:0 20px;border-bottom:1px solid #e2e8f0;background:#fff;overflow-x:auto}
.ml-tab{padding:10px 14px;border:none;border-bottom:2px solid transparent;background:transparent;font-size:12px;font-weight:600;color:#64748b;cursor:pointer;white-space:nowrap}
.ml-tab:hover{color:#0f172a}
.ml-tab.is-active{color:#2563eb;border-bottom-color:#2563eb}
.ml-modal-body{padding:18px 20px;overflow-y:auto;flex:1;background:#fff}
.ml-tab-pane{display:none}
.ml-tab-pane.is-active{display:block}
.ml-detail-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.ml-detail-item{background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:9px 12px;min-width:0}
.ml-detail-item.span-2{grid-column:span 2}
.ml-detail-item.span-3{grid-column:span 3}
.ml-detail-label{font-size:11px;color:#64748b;margin-bottom:3px}
.ml-detail-val{font-size:12px;color:#0f172a;word-break:break-all;overflow-wrap:anywhere;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
.ml-diff-table{width:100%;border-collapse:collapse;margin-top:12px;font-size:12px}
.ml-diff-table th,.ml-diff-table td{padding:8px 10px;border:1px solid #e2e8f0;text-align:left;vertical-align:top;word-break:break-all}
.ml-diff-table th{background:#f8fafc;color:#475569;font-weight:600}
.ml-diff-old{background:#fef2f2;color:#991b1b}
.ml-diff-new{background:#f0fdf4;color:#166534}
.ml-json-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px}
.ml-json-pre{margin:0;padding:14px;background:#0f172a;color:#e2e8f0;border-radius:8px;font-size:12px;line-height:1.55;max-height:420px;overflow:auto;white-space:pre-wrap;word-break:break-all;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
.ml-modal-foot{padding:12px 20px;border-top:1px solid #e2e8f0;background:#f8fafc;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
.ml-section-title{margin:16px 0 8px;font-size:13px;font-weight:700;color:#0f172a}
.ml-event-list{display:flex;flex-direction:column;gap:8px}
.ml-event-item{border:1px solid #e2e8f0;border-left:3px solid #2563eb;border-radius:6px;padding:8px 12px;background:#f8fafc}
.ml-event-head{display:flex;justify-content:space-between;font-size:12px;font-weight:600;color:#0f172a;margin-bottom:4px}
.ml-event-time{font-weight:400;color:#64748b;font-family:monospace;font-size:11px}

@media (max-width:1200px){
    .ml-kpi-grid{grid-template-columns:repeat(3,minmax(0,1fr))}
    .ml-charts{grid-template-columns:1fr 1fr}
    .ml-charts .ml-chart-card:first-child{grid-column:span 2}
    .ml-adv-grid{grid-template-columns:repeat(3,minmax(0,1fr))}
}
@media (max-width:768px){
    .main .body.container.mirai-logs-container{padding-left:10px;padding-right:10px}
    .ml-header{align-items:center;gap:10px;margin:8px 0 12px}
    .ml-header-title h2{font-size:19px}
    .ml-header-actions{margin-left:auto;flex-wrap:nowrap}
    .ml-kpi-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;margin-bottom:12px}
    .ml-kpi{gap:5px;padding:11px 12px;border-radius:8px}
    .ml-kpi-top{font-size:11px}
    .ml-kpi-top span:last-child{display:none}
    .ml-kpi-val{font-size:21px}
    .ml-kpi-sub{font-size:10px;line-height:1.4}
    .ml-charts{grid-template-columns:1fr;gap:8px;margin-bottom:12px}
    .ml-charts .ml-chart-card:first-child{grid-column:span 1}
    .ml-chart-card{padding:12px}
    .ml-chart-box{height:180px}
    .ml-quickbar{flex-wrap:nowrap;padding:10px;gap:8px}
    .ml-pills{flex:1;min-width:0;flex-wrap:nowrap;overflow-x:auto;padding-bottom:2px;scrollbar-width:none;-webkit-overflow-scrolling:touch}
    .ml-pills::-webkit-scrollbar{display:none}
    .ml-pill{flex-shrink:0;padding:5px 10px;font-size:11px}
    .ml-filter-bar{padding:10px}
    .ml-search-row{gap:8px}
    .ml-input,.ml-select{height:36px}
    .ml-search-input{flex:1 0 100%;width:100%;min-width:0}
    .ml-search-row>.ml-select{flex:1;min-width:0;width:calc(50% - 4px)}
    .ml-search-row>label{flex:1 0 100%;min-height:28px}
    .ml-search-row>.ml-btn{flex:1;min-width:0;height:36px}
    .ml-adv-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
    .ml-toolbar{align-items:stretch;padding:10px;gap:10px}
    .ml-toolbar-group{width:100%;gap:8px}
    .ml-toolbar-group .ml-count{flex:1;line-height:1.6}
    .ml-toolbar-group .ml-btn{flex:1 1 140px;min-height:36px}
    .ml-toolbar-group>.ml-select{flex:1;min-width:0}
    .ml-mobile-check-all{display:inline-flex;align-items:center;gap:6px;min-height:32px;color:#475569;font-size:12px;white-space:nowrap;cursor:pointer}
    .ml-mobile-check-all input,.ml-col-check input{width:16px;height:16px;margin:0}
    .ml-table-scroll{overflow:visible}
    table.ml-table{display:block;min-width:0;background:#f8fafc}
    table.ml-table colgroup,table.ml-table thead{display:none}
    table.ml-table tbody{display:block;padding:10px}
    table.ml-table tbody tr{position:relative;display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px;margin-bottom:10px;padding:12px;background:#fff;border:1px solid #e2e8f0;border-radius:9px;box-shadow:0 1px 2px rgba(15,23,42,.03)}
    table.ml-table tbody tr:last-child{margin-bottom:0}
    table.ml-table tbody tr.is-error-row{background:#fffafa;border-color:#fecaca}
    table.ml-table tbody td{display:block;padding:0;border:0;overflow:visible;font-size:12px}
    table.ml-table tbody td.ml-col-check{position:absolute;top:13px;left:12px;width:18px;padding:0!important;z-index:1}
    table.ml-table tbody td:nth-child(2){grid-column:1;grid-row:1;min-width:0;padding-left:26px}
    table.ml-table tbody td:nth-child(3){grid-column:2;grid-row:1;text-align:right;white-space:nowrap}
    table.ml-table tbody td:nth-child(4){grid-column:1 / -1;grid-row:3;display:flex;align-items:center;gap:6px;min-width:0}
    table.ml-table tbody td:nth-child(5){grid-column:1 / -1;grid-row:4;padding-top:8px;border-top:1px dashed #e2e8f0}
    table.ml-table tbody td:nth-child(6){grid-column:1 / -1;grid-row:2;padding:10px;background:#f8fafc;border-radius:6px}
    table.ml-table tbody td:nth-child(7){grid-column:1 / -1;grid-row:5}
    .ml-cell-id{font-size:10px;line-height:1.4}
    .ml-cell-time{font-size:11px}
    .ml-badge{font-size:10px;padding:2px 6px}
    .ml-badge-row{justify-content:flex-end}
    .ml-act-name{margin:0;font-family:inherit}
    .ml-act-name:before{content:'·';margin-right:6px;color:#94a3b8}
    .ml-msg{font-size:13px;line-height:1.6}
    .ml-target{margin:4px 0 0;max-width:100%;white-space:normal;word-break:break-all}
    .ml-cell-sub{margin-top:2px}
    .ml-ops{justify-content:flex-end;gap:8px}
    .ml-ops .ml-btn{flex:1;max-width:140px;min-height:34px}
    .ml-empty{grid-column:1 / -1;padding:36px 12px!important}
    .ml-pager{padding:12px 10px;justify-content:center}
    .ml-pager>.ml-count{width:100%;text-align:center}
    .ml-pager .typecho-pager{width:100%}
    .ml-pager .typecho-pager-content ul{display:flex;flex-wrap:wrap;justify-content:center;gap:4px;margin:0;padding:0}
    .ml-modal-panel{top:0;left:0;transform:none;width:100%;max-width:none;height:100vh;height:100dvh;max-height:none;border-radius:0}
    .ml-modal-head{padding:12px 14px}
    .ml-modal-head h3{font-size:14px}
    .ml-modal-tabs{padding:0 8px}
    .ml-tab{padding:11px 12px}
    .ml-modal-body{padding:12px}
    .ml-detail-grid{grid-template-columns:1fr;gap:8px}
    .ml-detail-item.span-2,.ml-detail-item.span-3{grid-column:span 1}
    .ml-detail-item{padding:8px 10px}
    .ml-detail-val{font-size:11px;line-height:1.55}
    .ml-diff-table{table-layout:fixed;font-size:11px}
    .ml-diff-table th,.ml-diff-table td{padding:6px}
    .ml-json-pre{padding:10px;font-size:11px;max-height:45vh}
    .ml-event-head{flex-wrap:wrap;gap:4px}
    .ml-modal-foot{flex-direction:column;align-items:stretch;padding:10px 12px calc(10px + env(safe-area-inset-bottom));gap:8px}
    .ml-modal-foot>div{width:100%;flex-wrap:wrap}
    .ml-modal-foot>div .ml-btn{flex:1 1 140px;min-height:36px}
    .ml-modal-foot>#ml-modal-close-btn{width:100%;min-height:36px}
}
@media (max-width:480px){
    .ml-header-actions .ml-btn{padding:0 10px}
    .ml-kpi-sub{display:none}
    .ml-adv-grid{grid-template-columns:1fr}
    .ml-toolbar-group .ml-btn{flex-basis:100%}
    table.ml-table tbody{padding:8px}
    table.ml-table tbody tr{padding:11px}
    table.ml-table tbody td.ml-col-check{left:11px}
    .ml-pager .typecho-pager-content ul{gap:2px}
}
</style>

<div class="main">
    <div class="body container mirai-logs-container">
        <div class="mirai-logs-page">
            <!-- 标题栏 -->
            <div class="ml-header">
                <div>
                    <div class="ml-header-title">
                        <h2>操作日志中心</h2>
                    </div>
                </div>
                <div class="ml-header-actions">
                    <button type="button" class="ml-btn" id="ml-toggle-charts">收起图表</button>
                    <button type="button" class="ml-btn" onclick="location.reload();">刷新</button>
                </div>
            </div>

            <!-- KPI 指标卡 -->
            <div class="ml-kpi-grid">
                <a class="ml-kpi" style="--kpi-color:#2563eb" href="<?php echo htmlspecialchars($panelUrl); ?>">
                    <div class="ml-kpi-top"><span>日志总数</span><span>全部</span></div>
                    <div class="ml-kpi-val"><?php echo number_format($stats['total']); ?></div>
                    <div class="ml-kpi-sub">写入/变更 <?php echo number_format($stats['writes']); ?> 条</div>
                </a>
                <a class="ml-kpi" style="--kpi-color:#059669" href="<?php echo htmlspecialchars($panelUrl . '&date_from=' . $todayStr . '&date_to=' . $todayStr); ?>">
                    <div class="ml-kpi-top"><span>今日新增</span><span><?php echo htmlspecialchars($todayStr); ?></span></div>
                    <div class="ml-kpi-val"><?php echo number_format($stats['today']); ?></div>
                    <div class="ml-kpi-sub">按站点时区统计</div>
                </a>
                <a class="ml-kpi" style="--kpi-color:#0284c7" href="<?php echo htmlspecialchars($panelUrl . '&source=admin'); ?>">
                    <div class="ml-kpi-top"><span>系统后台</span><span>核心操作</span></div>
                    <div class="ml-kpi-val"><?php echo number_format($stats['admin']); ?></div>
                    <div class="ml-kpi-sub">页面与核心 Action</div>
                </a>
                <a class="ml-kpi" style="--kpi-color:#7c3aed" href="<?php echo htmlspecialchars($panelUrl . '&source=theme_admin'); ?>">
                    <div class="ml-kpi-top"><span>主题后台</span><span>管理操作</span></div>
                    <div class="ml-kpi-val"><?php echo number_format($stats['theme_admin']); ?></div>
                    <div class="ml-kpi-sub">设置/面板/备份/插件</div>
                </a>
                <a class="ml-kpi" style="--kpi-color:#16a34a" href="<?php echo htmlspecialchars($panelUrl . '&source=user_center'); ?>">
                    <div class="ml-kpi-top"><span>用户中心</span><span>用户操作</span></div>
                    <div class="ml-kpi-val"><?php echo number_format($stats['user_center']); ?></div>
                    <div class="ml-kpi-sub">认证/投稿/资产/订单</div>
                </a>
                <a class="ml-kpi" style="--kpi-color:#dc2626" href="<?php echo htmlspecialchars($panelUrl . '&errors_only=1'); ?>">
                    <div class="ml-kpi-top"><span>异常 / 失败</span><span>异常统计</span></div>
                    <div class="ml-kpi-val"><?php echo number_format($stats['errors']); ?></div>
                    <div class="ml-kpi-sub">警告、错误与失败请求</div>
                </a>
            </div>

            <!-- 可视化分析图表 -->
            <div class="ml-charts" id="ml-charts-panel">
                <div class="ml-chart-card">
                    <div class="ml-chart-head">
                        <h3>近 7 天活动趋势</h3>
                        <span>按来源与异常分类</span>
                    </div>
                    <div class="ml-chart-box">
                        <canvas id="ml-chart-trend"></canvas>
                    </div>
                </div>
                <div class="ml-chart-card">
                    <div class="ml-chart-head">
                        <h3>日志来源分布</h3>
                        <span>全部累计</span>
                    </div>
                    <div class="ml-chart-box">
                        <canvas id="ml-chart-source"></canvas>
                    </div>
                </div>
                <div class="ml-chart-card">
                    <div class="ml-chart-head">
                        <h3>活跃模块 TOP 8</h3>
                        <span>按记录数排序</span>
                    </div>
                    <div class="ml-chart-box">
                        <canvas id="ml-chart-modules"></canvas>
                    </div>
                </div>
            </div>

            <!-- 列表主卡片 -->
            <div class="ml-card">
                <!-- 快捷分类标签 -->
                <div class="ml-quickbar">
                    <div class="ml-pills">
                        <a class="ml-pill <?php echo $activeQuick === 'all' ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars($panelUrl); ?>">全部 <span class="ml-pill-num"><?php echo number_format($stats['total']); ?></span></a>
                        <a class="ml-pill <?php echo $activeQuick === 'write' ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars($panelUrl . '&only_write=1'); ?>">变更/异常</a>
                        <a class="ml-pill <?php echo $activeQuick === 'admin' ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars($panelUrl . '&source=admin'); ?>">系统后台 <span class="ml-pill-num"><?php echo number_format($stats['admin']); ?></span></a>
                        <a class="ml-pill <?php echo $activeQuick === 'theme_admin' ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars($panelUrl . '&source=theme_admin'); ?>">主题后台 <span class="ml-pill-num"><?php echo number_format($stats['theme_admin']); ?></span></a>
                        <a class="ml-pill <?php echo $activeQuick === 'user_center' ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars($panelUrl . '&source=user_center'); ?>">用户中心 <span class="ml-pill-num"><?php echo number_format($stats['user_center']); ?></span></a>
                        <a class="ml-pill <?php echo $activeQuick === 'payment' ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars($panelUrl . '&source=payment'); ?>">支付回调</a>
                        <a class="ml-pill <?php echo $activeQuick === 'failed' ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars($panelUrl . '&errors_only=1'); ?>">失败/错误 <span class="ml-pill-num"><?php echo number_format($stats['errors']); ?></span></a>
                    </div>
                </div>

                <!-- 筛选区 -->
                <div class="ml-filter-bar">
                    <form method="get" action="<?php echo htmlspecialchars($options->adminUrl('extending.php', true)); ?>">
                        <input type="hidden" name="panel" value="<?php echo htmlspecialchars(MiraiCore_Logs_Service::PANEL_FILE); ?>">
                        <?php if ($filters['errors_only']): ?>
                            <input type="hidden" name="errors_only" value="1">
                        <?php endif; ?>
                        <div class="ml-search-row">
                            <input type="text" name="keyword" class="ml-input ml-search-input" placeholder="搜索操作摘要、参数、响应、用户名、地址、追踪编号或目标编号…" value="<?php echo htmlspecialchars($filters['keyword']); ?>">
                            <select name="source" class="ml-select">
                                <option value="">全部来源</option>
                                <?php foreach ($sourceLabels as $k => $label): ?>
                                    <option value="<?php echo htmlspecialchars($k); ?>" <?php echo $filters['source'] === $k ? 'selected' : ''; ?>><?php echo htmlspecialchars($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select name="level" class="ml-select">
                                <option value="">全部级别</option>
                                <?php foreach ($levelLabels as $k => $label): ?>
                                    <option value="<?php echo htmlspecialchars($k); ?>" <?php echo $filters['level'] === $k ? 'selected' : ''; ?>><?php echo htmlspecialchars($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <label style="display:inline-flex;align-items:center;gap:5px;font-size:12px;color:#475569;cursor:pointer;white-space:nowrap;">
                                <input type="checkbox" name="only_write" value="1" <?php echo $filters['only_write'] ? 'checked' : ''; ?>>
                                仅看变更/异常
                            </label>
                            <button type="button" class="ml-btn" id="ml-toggle-adv"><?php echo $hasAdvancedFilter ? '收起筛选' : '高级筛选'; ?></button>
                            <button type="submit" class="ml-btn ml-btn-primary">搜索</button>
                            <?php if ($hasActiveFilter): ?>
                                <a href="<?php echo htmlspecialchars($panelUrl); ?>" class="ml-btn">重置</a>
                            <?php endif; ?>
                        </div>

                        <div class="ml-adv-grid <?php echo $hasAdvancedFilter ? 'is-open' : ''; ?>" id="ml-adv-panel">
                            <div class="ml-field">
                                <label>执行结果</label>
                                <select name="status" class="ml-select">
                                    <option value="">全部结果</option>
                                    <?php foreach ($statusLabels as $k => $label): ?>
                                        <option value="<?php echo htmlspecialchars($k); ?>" <?php echo $filters['status'] === $k ? 'selected' : ''; ?>><?php echo htmlspecialchars($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="ml-field">
                                <label>请求方法</label>
                                <select name="method" class="ml-select">
                                    <option value="">全部方法</option>
                                    <?php foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $m): ?>
                                        <option value="<?php echo $m; ?>" <?php echo $filters['method'] === $m ? 'selected' : ''; ?>><?php echo htmlspecialchars($methodLabels[$m] ?? $m); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="ml-field">
                                <label>模块</label>
                                <select name="module" class="ml-select">
                                    <option value="">全部模块</option>
                                    <?php foreach ($filterOptions['modules'] as $mod): ?>
                                        <option value="<?php echo htmlspecialchars($mod); ?>" <?php echo $filters['module'] === $mod ? 'selected' : ''; ?>><?php echo htmlspecialchars($moduleLabels[$mod] ?? '其他模块'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="ml-field">
                                <label>操作</label>
                                <select name="action_name" class="ml-select">
                                    <option value="">全部操作</option>
                                    <?php foreach ($filterOptions['actions'] as $act): ?>
                                        <option value="<?php echo htmlspecialchars($act); ?>" <?php echo $filters['action'] === $act ? 'selected' : ''; ?>><?php echo htmlspecialchars($actionLabels[$act] ?? '其他操作'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="ml-field">
                                <label>用户编号</label>
                                <input type="number" name="uid" class="ml-input" min="0" placeholder="如 1 或 0" value="<?php echo htmlspecialchars($filters['uid']); ?>">
                            </div>
                            <div class="ml-field">
                                <label>网络地址</label>
                                <input type="text" name="ip" class="ml-input" placeholder="模糊匹配" value="<?php echo htmlspecialchars($filters['ip']); ?>">
                            </div>
                            <div class="ml-field">
                                <label>开始日期</label>
                                <input type="date" name="date_from" class="ml-input" value="<?php echo htmlspecialchars($filters['date_from']); ?>">
                            </div>
                            <div class="ml-field">
                                <label>结束日期</label>
                                <input type="date" name="date_to" class="ml-input" value="<?php echo htmlspecialchars($filters['date_to']); ?>">
                            </div>
                            <div class="ml-field">
                                <label>每页条数</label>
                                <select name="per_page" class="ml-select">
                                    <?php foreach ([20, 30, 50, 100] as $pp): ?>
                                        <option value="<?php echo $pp; ?>" <?php echo $perPage === $pp ? 'selected' : ''; ?>><?php echo $pp; ?> 条/页</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </form>
                </div>

                <!-- 批量操作与清理栏 -->
                <div class="ml-toolbar">
                    <div class="ml-toolbar-group">
                        <label class="ml-mobile-check-all"><input type="checkbox" class="ml-check-all-control"> 全选本页</label>
                        <span class="ml-count">共 <strong><?php echo number_format($total); ?></strong> 条记录（第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页）</span>
                        <button type="button" class="ml-btn ml-btn-danger" id="ml-batch-delete" disabled>删除选中 (<span id="ml-selected-count">0</span>)</button>
                        <?php if ($hasActiveFilter && $total > 0): ?>
                            <button type="button" class="ml-btn ml-btn-warn" id="ml-delete-filtered">删除筛选结果 (<?php echo number_format($total); ?>)</button>
                        <?php endif; ?>
                    </div>
                    <div class="ml-toolbar-group">
                        <select id="ml-clear-days" class="ml-select">
                            <option value="1">清理 1 天前</option>
                            <option value="7">清理 7 天前</option>
                            <option value="14">清理 14 天前</option>
                            <option value="30" selected>清理 30 天前</option>
                            <option value="90">清理 90 天前</option>
                            <option value="0">清空全部日志</option>
                        </select>
                        <button type="button" class="ml-btn ml-btn-warn" id="ml-clear-btn">执行清理</button>
                    </div>
                </div>

                <!-- 日志数据表格（百分比 colgroup 总计 100%，彻底修复挤压重叠） -->
                <div class="ml-table-scroll">
                    <table class="ml-table">
                        <colgroup>
                            <col style="width:3.5%">
                            <col style="width:14%">
                            <col style="width:11.5%">
                            <col style="width:12%">
                            <col style="width:14%">
                            <col style="width:35.5%">
                            <col style="width:9.5%">
                        </colgroup>
                        <thead>
                            <tr>
                                <th class="ml-col-check"><input type="checkbox" id="ml-check-all" class="ml-check-all-control" title="全选"></th>
                                <th>编号 / 时间 / 耗时</th>
                                <th>来源 / 结果</th>
                                <th>模块 / 操作</th>
                                <th>操作用户 / 地址</th>
                                <th>具体操作</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($list)): ?>
                                <?php foreach ($list as $row):
                                    $id = (int)$row['id'];
                                    $src = (string)$row['source'];
                                    $lvl = (string)$row['level'];
                                    $st = (string)$row['status'];
                                    $httpCode = (int)$row['http_code'];
                                    $httpCls = $httpCode >= 400 ? 'ml-http-err' : ($httpCode >= 300 ? 'ml-http-redir' : ($httpCode >= 200 ? 'ml-http-ok' : ''));
                                    $rowCls = '';
                                    if ($lvl === 'error' || $st === 'failed') {
                                        $rowCls = 'is-error-row';
                                    }
                                    $userDisplay = (int)$row['uid'] > 0
                                        ? ($row['screen_name'] !== '' ? $row['screen_name'] : $row['username'])
                                        : '访客';
                                ?>
                                    <tr class="<?php echo $rowCls; ?>" data-log-id="<?php echo $id; ?>">
                                        <td class="ml-col-check"><input type="checkbox" class="ml-row-check" value="<?php echo $id; ?>"></td>
                                        <td>
                                            <div class="ml-cell-id">编号 <?php echo $id; ?> · <?php echo (int)$row['duration_ms']; ?> 毫秒</div>
                                            <div class="ml-cell-time"><?php echo htmlspecialchars(MiraiCore_Logs_Service::formatTime((int)$row['created'], 'Y-m-d H:i:s')); ?></div>
                                        </td>
                                        <td>
                                            <span class="ml-badge ml-src-<?php echo htmlspecialchars($src); ?>"><?php echo htmlspecialchars($sourceLabels[$src] ?? '其他来源'); ?></span>
                                            <div class="ml-badge-row">
                                                <span class="ml-badge ml-st-<?php echo htmlspecialchars($st); ?>"><?php echo htmlspecialchars($statusLabels[$st] ?? '未知结果'); ?></span>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="ml-mod-name"><?php echo htmlspecialchars($moduleLabels[$row['module']] ?? '其他模块'); ?></div>
                                            <div class="ml-act-name"><?php echo htmlspecialchars($actionLabels[$row['action']] ?? '其他操作'); ?></div>
                                        </td>
                                        <td>
                                            <div class="ml-user-name"><?php echo htmlspecialchars($userDisplay); ?></div>
                                            <div class="ml-cell-sub">
                                                <?php if ((int)$row['uid'] > 0): ?>用户编号 <?php echo (int)$row['uid']; ?> · <?php echo htmlspecialchars($userGroupLabels[$row['user_group']] ?? '用户'); ?><?php else: ?>访客<?php endif; ?>
                                            </div>
                                            <div class="ml-cell-sub" style="font-family:monospace;">
                                                <?php echo htmlspecialchars($row['ip'] ?: '-'); ?> · <span class="<?php echo $httpCls; ?>"><?php echo $httpCode; ?></span>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="ml-msg">
                                                <?php echo htmlspecialchars($row['message'] ?: '-'); ?>
                                                <?php if ($row['target_type'] !== '' || $row['target_id'] !== ''): ?>
                                                    <span class="ml-target"><?php echo htmlspecialchars($targetTypeLabels[$row['target_type']] ?? '操作对象'); ?><?php echo $row['target_id'] !== '' ? '：' . htmlspecialchars($row['target_id']) : ''; ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="ml-ops">
                                                <button type="button" class="ml-btn ml-btn-xs ml-view-btn" data-id="<?php echo $id; ?>">详情</button>
                                                <button type="button" class="ml-btn ml-btn-xs ml-btn-danger ml-del-btn" data-id="<?php echo $id; ?>">删除</button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" class="ml-empty">暂无符合条件的日志记录</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPages > 1): ?>
                    <div class="ml-pager">
                        <span class="ml-count">显示第 <?php echo $total > 0 ? (($page - 1) * $perPage + 1) : 0; ?> - <?php echo min($total, $page * $perPage); ?> 条，共 <?php echo number_format($total); ?> 条</span>
                        <div class="typecho-pager">
                            <div class="typecho-pager-content">
                                <ul>
                                    <?php
                                    $pageNav = new \Typecho\Widget\Helper\PageNavigator\Box(
                                        $total,
                                        $page,
                                        $perPage,
                                        \Typecho\Request::getInstance()->makeUriByRequest('page={page}')
                                    );
                                    $pageNav->render('&laquo;', '&raquo;');
                                    ?>
                                </ul>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- 详情弹窗 -->
<div class="ml-modal" id="ml-modal" role="dialog" aria-modal="true">
    <div class="ml-modal-mask" id="ml-modal-mask"></div>
    <div class="ml-modal-panel">
        <div class="ml-modal-head">
            <h3 id="ml-modal-title">日志详情</h3>
            <button type="button" class="ml-modal-close" id="ml-modal-close" aria-label="关闭">&times;</button>
        </div>
        <div class="ml-modal-tabs" id="ml-modal-tabs" style="display:none;">
            <button type="button" class="ml-tab is-active" data-tab="overview">概览与变更</button>
            <button type="button" class="ml-tab" data-tab="params">请求参数</button>
            <button type="button" class="ml-tab" data-tab="response">响应结果</button>
            <button type="button" class="ml-tab" data-tab="context">上下文 / 事件</button>
        </div>
        <div class="ml-modal-body" id="ml-modal-body">
            <div style="text-align:center;color:#64748b;padding:40px;">加载中...</div>
        </div>
        <div class="ml-modal-foot">
            <div style="display:flex;gap:8px;align-items:center;">
                <button type="button" class="ml-btn ml-btn-danger" id="ml-modal-delete" style="display:none;">删除该条日志</button>
                <button type="button" class="ml-btn" id="ml-modal-copy-trace" style="display:none;">复制追踪编号</button>
            </div>
            <button type="button" class="ml-btn" id="ml-modal-close-btn">关闭</button>
        </div>
    </div>
</div>

<?php include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/copyright.php'; ?>
<?php include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/footer.php'; ?>

<script src="<?php echo htmlspecialchars($chartJsUrl); ?>"></script>
<script>
(function(cfg) {
    'use strict';

    var currentDetailId = 0;
    var currentTraceId = '';
    var currentDetailXhr = null;
    var deletePending = false;

    function esc(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function parseJsonSafe(raw) {
        if (raw === null || raw === undefined || raw === '') return null;
        if (typeof raw !== 'string') return raw;
        try { return JSON.parse(raw); } catch (e) { return null; }
    }

    function formatJson(raw) {
        if (raw === null || raw === undefined || raw === '') return '';
        var parsed = parseJsonSafe(raw);
        if (parsed !== null) {
            return JSON.stringify(parsed, null, 2);
        }
        return String(raw);
    }

    function copyText(text, btn) {
        var done = function() {
            if (!btn) return;
            var old = btn.textContent;
            btn.textContent = '已复制';
            setTimeout(function() { btn.textContent = old; }, 1400);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done).catch(function() { fallbackCopy(text); done(); });
        } else {
            fallbackCopy(text);
            done();
        }
    }

    function fallbackCopy(text) {
        var ta = document.createElement('textarea');
        ta.value = text;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
    }

    function initCharts() {
        if (typeof Chart === 'undefined' || !cfg.analytics) return;
        var a = cfg.analytics;

        // 1. 近 7 天趋势图
        var trendEl = document.getElementById('ml-chart-trend');
        if (trendEl && a.trend) {
            new Chart(trendEl, {
                type: 'bar',
                data: {
                    labels: a.trend.labels || [],
                    datasets: [
                        { label: '日志总量', data: a.trend.total || [], backgroundColor: '#3b82f6', borderRadius: 3 },
                        { label: '异常/失败', data: a.trend.errors || [], type: 'line', borderColor: '#ef4444', backgroundColor: 'rgba(239,68,68,.15)', tension: 0.35, pointRadius: 3, fill: false }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } } },
                    scales: {
                        x: { grid: { display: false }, ticks: { font: { size: 11 } } },
                        y: { beginAtZero: true, ticks: { precision: 0, font: { size: 11 } }, grid: { color: '#f1f5f9' } }
                    }
                }
            });
        }

        // 2. 来源分布环形图
        var srcEl = document.getElementById('ml-chart-source');
        if (srcEl && a.sources) {
            var colorMap = {
                admin: '#3b82f6',
                theme_admin: '#8b5cf6',
                user_center: '#10b981',
                payment: '#f59e0b',
                theme: '#94a3b8',
                plugin: '#ec4899'
            };
            var labels = [], values = [], colors = [];
            Object.keys(a.sources).forEach(function(k) {
                var v = parseInt(a.sources[k], 10) || 0;
                if (v > 0) {
                    labels.push((cfg.sourceLabels && cfg.sourceLabels[k]) || k);
                    values.push(v);
                    colors.push(colorMap[k] || '#64748b');
                }
            });
            if (values.length === 0) {
                labels = ['暂无数据'];
                values = [1];
                colors = ['#e2e8f0'];
            }
            new Chart(srcEl, {
                type: 'doughnut',
                data: { labels: labels, datasets: [{ data: values, backgroundColor: colors, borderWidth: 1, borderColor: '#fff' }] },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '58%',
                    plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } } }
                }
            });
        }

        // 3. 活跃模块 TOP 8
        var modEl = document.getElementById('ml-chart-modules');
        if (modEl) {
            var mods = Array.isArray(a.top_modules) ? a.top_modules : [];
            var mLabels = mods.length ? mods.map(function(x) { return x.module; }) : ['暂无数据'];
            var mVals = mods.length ? mods.map(function(x) { return x.count; }) : [0];
            new Chart(modEl, {
                type: 'bar',
                data: {
                    labels: mLabels,
                    datasets: [{ label: '日志数', data: mVals, backgroundColor: '#6366f1', borderRadius: 4, barThickness: 14 }]
                },
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: {
                        x: { beginAtZero: true, ticks: { precision: 0, font: { size: 11 } }, grid: { color: '#f1f5f9' } },
                        y: { grid: { display: false }, ticks: { font: { size: 11 } } }
                    }
                }
            });
        }
    }

    function postAction(data, callback) {
        var params = ['_token=' + encodeURIComponent(cfg.token)];
        Object.keys(data).forEach(function(k) {
            var val = data[k];
            if (Array.isArray(val)) {
                val.forEach(function(item) {
                    params.push(encodeURIComponent(k + '[]') + '=' + encodeURIComponent(item));
                });
            } else {
                params.push(encodeURIComponent(k) + '=' + encodeURIComponent(val));
            }
        });
        var xhr = new XMLHttpRequest();
        xhr.open('POST', cfg.actionUrl, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
        xhr.onreadystatechange = function() {
            if (xhr.readyState !== 4) return;
            var res = null;
            try { res = JSON.parse(xhr.responseText); } catch (e) { res = { success: false, message: '响应解析失败 (HTTP ' + xhr.status + ')' }; }
            callback(res);
        };
        xhr.send(params.join('&'));
    }

    function getSelectedIds() {
        var ids = [];
        document.querySelectorAll('.ml-row-check:checked').forEach(function(cb) { ids.push(cb.value); });
        return ids;
    }

    function syncSelectedState() {
        var ids = getSelectedIds();
        var countEl = document.getElementById('ml-selected-count');
        var batchBtn = document.getElementById('ml-batch-delete');
        var allChecks = document.querySelectorAll('.ml-row-check');
        var checkAllBoxes = document.querySelectorAll('.ml-check-all-control');
        if (countEl) countEl.textContent = ids.length;
        if (batchBtn) batchBtn.disabled = ids.length === 0;
        checkAllBoxes.forEach(function(box) {
            box.checked = allChecks.length > 0 && ids.length === allChecks.length;
            box.indeterminate = ids.length > 0 && ids.length < allChecks.length;
        });
    }

    function detailItem(label, val, cls) {
        return '<div class="ml-detail-item' + (cls ? ' ' + cls : '') + '">'
            + '<div class="ml-detail-label">' + esc(label) + '</div>'
            + '<div class="ml-detail-val">' + esc(val) + '</div></div>';
    }

    function renderVal(v) {
        if (v === null || v === undefined) return '<span style="color:#94a3b8;">空</span>';
        if (typeof v === 'object') return esc(JSON.stringify(v));
        return esc(String(v));
    }

    function renderDiffTable(title, diffObj) {
        var keys = Object.keys(diffObj || {});
        if (!keys.length) return '';
        var rows = keys.map(function(k) {
            var item = diffObj[k] || {};
            return '<tr><td style="font-family:monospace;font-weight:600;">' + esc(k) + '</td>'
                + '<td class="ml-diff-old">' + renderVal(item.before) + '</td>'
                + '<td class="ml-diff-new">' + renderVal(item.after) + '</td></tr>';
        }).join('');
        return '<div class="ml-section-title">' + esc(title) + '</div>'
            + '<table class="ml-diff-table"><thead><tr><th style="width:26%">字段</th><th style="width:37%">变更前</th><th style="width:37%">变更后</th></tr></thead><tbody>' + rows + '</tbody></table>';
    }

    function jsonPane(title, raw) {
        var formatted = formatJson(raw);
        if (!formatted) return '<div style="text-align:center;color:#94a3b8;padding:36px;">无数据</div>';
        return '<div class="ml-json-head"><strong>' + esc(title) + '</strong>'
            + '<button type="button" class="ml-btn ml-btn-xs ml-copy-json">复制数据</button></div>'
            + '<pre class="ml-json-pre">' + esc(formatted) + '</pre>';
    }

    function openModal(id) {
        var modal = document.getElementById('ml-modal');
        var body = document.getElementById('ml-modal-body');
        var title = document.getElementById('ml-modal-title');
        var tabs = document.getElementById('ml-modal-tabs');
        var delBtn = document.getElementById('ml-modal-delete');
        var copyTraceBtn = document.getElementById('ml-modal-copy-trace');
        if (!modal || !body) return;

        if (currentDetailXhr) {
            var previousXhr = currentDetailXhr;
            currentDetailXhr = null;
            previousXhr.abort();
        }
        currentDetailId = id;
        currentTraceId = '';
        title.textContent = '日志详情（编号 ' + id + '）';
        tabs.style.display = 'none';
        delBtn.style.display = 'none';
        copyTraceBtn.style.display = 'none';
        body.innerHTML = '<div style="text-align:center;color:#64748b;padding:40px;">加载中...</div>';
        modal.classList.add('is-open');

        var xhr = new XMLHttpRequest();
        currentDetailXhr = xhr;
        xhr.open('GET', cfg.actionUrl + (cfg.actionUrl.indexOf('?') === -1 ? '?' : '&') + 'do=detail&id=' + encodeURIComponent(id), true);
        xhr.onreadystatechange = function() {
            if (xhr !== currentDetailXhr || String(currentDetailId) !== String(id)) return;
            if (xhr.readyState !== 4) return;
            currentDetailXhr = null;
            try {
                var res = JSON.parse(xhr.responseText);
                if (!res || !res.success || !res.data) {
                    body.innerHTML = '<div style="text-align:center;color:#dc2626;padding:40px;">' + esc((res && res.message) || '加载失败') + '</div>';
                    return;
                }
                var d = res.data;
                currentTraceId = d.trace_id || '';
                var userText = parseInt(d.uid, 10) > 0
                    ? ((d.screen_name || d.username || '-') + '（用户编号 ' + d.uid + '，' + (d.user_group_label || '用户') + '）')
                    : '访客';
                var targetText = (d.target_type || d.target_id) ? ((d.target_type_label || '操作对象') + (d.target_id ? '：' + d.target_id : '')) : '-';
                var ctxObj = parseJsonSafe(d.context);

                var overviewHtml = '<div class="ml-detail-grid">'
                    + detailItem('记录编号', d.id)
                    + detailItem('时间（站点时区）', d.created_text)
                    + detailItem('请求追踪编号', d.trace_id || '-')
                    + detailItem('来源', d.source_label)
                    + detailItem('模块 / 操作', d.module_label + ' / ' + d.action_label)
                    + detailItem('执行结果', d.status_label)
                    + detailItem('请求方式', d.method_label)
                    + detailItem('响应状态码', d.http_code)
                    + detailItem('耗时', d.duration_ms + ' 毫秒')
                    + detailItem('操作用户', userText, 'span-2')
                    + detailItem('目标对象', targetText)
                    + detailItem('客户端地址', d.ip || '-')
                    + detailItem('原始连接地址', d.ip_raw || '-', 'span-2')
                    + detailItem('具体操作', d.message || '-', 'span-3')
                    + detailItem('请求地址', d.url || '-', 'span-3')
                    + detailItem('来源页面', d.referer || '-', 'span-3')
                    + detailItem('浏览器标识', d.user_agent || '-', 'span-3')
                    + '</div>';

                if (ctxObj && ctxObj.profile_diff) {
                    overviewHtml += renderDiffTable('个人资料变更对比', ctxObj.profile_diff);
                }
                if (ctxObj && ctxObj.config_diff) {
                    overviewHtml += renderDiffTable('主题配置变更对比', ctxObj.config_diff);
                }

                var contextHtml = '';
                if (ctxObj && Array.isArray(ctxObj.events) && ctxObj.events.length) {
                    contextHtml += '<div class="ml-section-title" style="margin-top:0;">业务钩子事件时间线</div><div class="ml-event-list">';
                    ctxObj.events.forEach(function(ev) {
                        contextHtml += '<div class="ml-event-item"><div class="ml-event-head"><span>' + esc(ev.event) + '</span><span class="ml-event-time">' + esc(ev.time || '') + '</span></div>'
                            + '<div style="font-family:monospace;font-size:11px;color:#334155;word-break:break-all;">' + esc(JSON.stringify(ev.data || {})) + '</div></div>';
                    });
                    contextHtml += '</div><div class="ml-section-title">完整上下文 JSON</div>';
                }
                contextHtml += jsonPane('上下文 / 变更详情', d.context);

                body.innerHTML = ''
                    + '<div class="ml-tab-pane is-active" data-pane="overview">' + overviewHtml + '</div>'
                    + '<div class="ml-tab-pane" data-pane="params">' + jsonPane('请求参数（已脱敏）', d.params) + '</div>'
                    + '<div class="ml-tab-pane" data-pane="response">' + jsonPane('响应结果（已脱敏）', d.response) + '</div>'
                    + '<div class="ml-tab-pane" data-pane="context">' + contextHtml + '</div>';

                tabs.style.display = 'flex';
                tabs.querySelectorAll('.ml-tab').forEach(function(t) {
                    t.classList.toggle('is-active', t.getAttribute('data-tab') === 'overview');
                });
                delBtn.style.display = 'inline-flex';
                if (currentTraceId) copyTraceBtn.style.display = 'inline-flex';

                body.querySelectorAll('.ml-copy-json').forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        var pre = btn.parentNode.nextElementSibling;
                        if (pre) copyText(pre.textContent, btn);
                    });
                });
            } catch (e) {
                body.innerHTML = '<div style="text-align:center;color:#dc2626;padding:40px;">响应解析失败</div>';
            }
        };
        xhr.send();
    }

    function closeModal() {
        if (currentDetailXhr) {
            var xhr = currentDetailXhr;
            currentDetailXhr = null;
            xhr.abort();
        }
        var modal = document.getElementById('ml-modal');
        if (modal) modal.classList.remove('is-open');
    }

    function deleteIds(ids) {
        if (!ids || !ids.length || deletePending) return;
        var msg = ids.length === 1
            ? '确定要删除日志 #' + ids[0] + ' 吗？'
            : '确定要删除选中的 ' + ids.length + ' 条日志吗？此操作不可恢复。';
        if (!confirm(msg)) return;
        deletePending = true;
        postAction({ do: 'delete', ids: ids }, function(res) {
            deletePending = false;
            if (res && res.success) {
                location.reload();
            } else {
                alert((res && res.message) || '删除失败');
            }
        });
    }

    function init() {
        initCharts();

        var chartsBtn = document.getElementById('ml-toggle-charts');
        var chartsPanel = document.getElementById('ml-charts-panel');
        if (chartsBtn && chartsPanel) {
            try {
                if (localStorage.getItem('mirai_logs_hide_charts') === '1') {
                    chartsPanel.classList.add('is-collapsed');
                    chartsBtn.textContent = '展开图表';
                }
            } catch (e) {}
            chartsBtn.addEventListener('click', function() {
                var hidden = chartsPanel.classList.toggle('is-collapsed');
                chartsBtn.textContent = hidden ? '展开图表' : '收起图表';
                try { localStorage.setItem('mirai_logs_hide_charts', hidden ? '1' : '0'); } catch (e) {}
            });
        }

        var advBtn = document.getElementById('ml-toggle-adv');
        var advPanel = document.getElementById('ml-adv-panel');
        if (advBtn && advPanel) {
            advBtn.addEventListener('click', function() {
                var open = advPanel.classList.toggle('is-open');
                advBtn.textContent = open ? '收起筛选' : '高级筛选';
            });
        }

        document.querySelectorAll('.ml-check-all-control').forEach(function(checkAll) {
            checkAll.addEventListener('change', function() {
                document.querySelectorAll('.ml-row-check').forEach(function(cb) { cb.checked = checkAll.checked; });
                syncSelectedState();
            });
        });
        document.querySelectorAll('.ml-row-check').forEach(function(cb) {
            cb.addEventListener('change', syncSelectedState);
        });

        var batchBtn = document.getElementById('ml-batch-delete');
        if (batchBtn) {
            batchBtn.addEventListener('click', function() { deleteIds(getSelectedIds()); });
        }

        document.querySelectorAll('.ml-view-btn').forEach(function(btn) {
            btn.addEventListener('click', function() { openModal(btn.getAttribute('data-id')); });
        });
        document.querySelectorAll('.ml-del-btn').forEach(function(btn) {
            btn.addEventListener('click', function() { deleteIds([btn.getAttribute('data-id')]); });
        });

        var delFilteredBtn = document.getElementById('ml-delete-filtered');
        if (delFilteredBtn) {
            delFilteredBtn.addEventListener('click', function() {
                if (!confirm('确定要删除当前筛选条件下的全部 ' + cfg.total + ' 条日志吗？此操作不可恢复。')) return;
                delFilteredBtn.disabled = true;
                delFilteredBtn.textContent = '删除中...';
                postAction(Object.assign({ do: 'delete_filtered' }, cfg.filters), function(res) {
                    if (res && res.success) {
                        alert(res.message || ('已删除 ' + res.deleted + ' 条日志'));
                        location.reload();
                    } else {
                        alert((res && res.message) || '删除失败');
                        delFilteredBtn.disabled = false;
                        delFilteredBtn.textContent = '删除筛选结果 (' + cfg.total + ')';
                    }
                });
            });
        }

        var clearBtn = document.getElementById('ml-clear-btn');
        if (clearBtn) {
            clearBtn.addEventListener('click', function() {
                var sel = document.getElementById('ml-clear-days');
                var days = parseInt(sel.value, 10);
                var label = sel.options[sel.selectedIndex].text;
                if (!confirm('确定要' + label + '吗？此操作不可恢复。')) return;
                clearBtn.disabled = true;
                clearBtn.textContent = '清理中...';
                postAction({ do: 'clear', days: days }, function(res) {
                    if (res && res.success) {
                        alert(res.message || ('已清理 ' + res.deleted + ' 条日志'));
                        location.reload();
                    } else {
                        alert((res && res.message) || '清理失败');
                        clearBtn.disabled = false;
                        clearBtn.textContent = '执行清理';
                    }
                });
            });
        }

        document.querySelectorAll('#ml-modal-tabs .ml-tab').forEach(function(tabBtn) {
            tabBtn.addEventListener('click', function() {
                var target = tabBtn.getAttribute('data-tab');
                document.querySelectorAll('#ml-modal-tabs .ml-tab').forEach(function(t) {
                    t.classList.toggle('is-active', t === tabBtn);
                });
                document.querySelectorAll('#ml-modal-body .ml-tab-pane').forEach(function(p) {
                    p.classList.toggle('is-active', p.getAttribute('data-pane') === target);
                });
            });
        });

        var copyTraceBtn = document.getElementById('ml-modal-copy-trace');
        if (copyTraceBtn) {
            copyTraceBtn.addEventListener('click', function() {
                if (currentTraceId) copyText(currentTraceId, copyTraceBtn);
            });
        }

        var modalClose = document.getElementById('ml-modal-close');
        var modalCloseBtn = document.getElementById('ml-modal-close-btn');
        var modalMask = document.getElementById('ml-modal-mask');
        var modalDel = document.getElementById('ml-modal-delete');
        if (modalClose) modalClose.addEventListener('click', closeModal);
        if (modalCloseBtn) modalCloseBtn.addEventListener('click', closeModal);
        if (modalMask) modalMask.addEventListener('click', closeModal);
        if (modalDel) {
            modalDel.addEventListener('click', function() {
                if (currentDetailId > 0) deleteIds([String(currentDetailId)]);
            });
        }
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') closeModal();
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})(<?php echo $jsConfig; ?>);
</script>
