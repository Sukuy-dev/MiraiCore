<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class MiraiCore_Logs_Action extends Typecho_Widget implements Widget_Interface_Do
{
    public function action()
    {
        $user = Typecho_Widget::widget('Widget_User');
        if (!$user->hasLogin() || !$user->pass('administrator', true)) {
            $this->response->throwJson(['success' => false, 'message' => '无权限访问']);
        }

        $do = trim((string)$this->request->get('do', ''));

        switch ($do) {
            case 'detail':
                $this->detail();
                break;
            case 'delete':
                $this->delete();
                break;
            case 'clear':
                $this->clear();
                break;
            case 'delete_filtered':
                $this->deleteFiltered();
                break;
            default:
                $this->response->throwJson(['success' => false, 'message' => '未知操作']);
        }
    }

    private function verifyToken($name)
    {
        $security = Typecho_Widget::widget('Widget_Security');
        $token = trim((string)$this->request->get('_token'));
        $expected = $security->getToken($name);
        $valid = function_exists('hash_equals') ? hash_equals($expected, $token) : ($expected === $token);
        if ($token === '' || !$valid) {
            $this->response->throwJson(['success' => false, 'message' => '安全验证失败，请刷新页面重试']);
        }
    }

    private function detail()
    {
        $id = (int)$this->request->get('id', 0);
        if ($id <= 0) {
            $this->response->throwJson(['success' => false, 'message' => '参数错误']);
        }

        $row = MiraiCore_Logs_Service::getById($id);
        if (!$row) {
            $this->response->throwJson(['success' => false, 'message' => '日志不存在或已被删除']);
        }

        $sourceLabels = MiraiCore_Logs_Service::getSourceLabels();
        $levelLabels = MiraiCore_Logs_Service::getLevelLabels();
        $statusLabels = MiraiCore_Logs_Service::getStatusLabels();
        $moduleLabels = MiraiCore_Logs_Service::getModuleLabels();
        $actionLabels = MiraiCore_Logs_Service::getActionLabels();
        $methodLabels = MiraiCore_Logs_Service::getMethodLabels();
        $targetTypeLabels = MiraiCore_Logs_Service::getTargetTypeLabels();
        $userGroupLabels = MiraiCore_Logs_Service::getUserGroupLabels();

        $row['created_text'] = !empty($row['created']) ? MiraiCore_Logs_Service::formatTime((int)$row['created'], 'Y-m-d H:i:s') : '-';
        $row['source_label'] = $sourceLabels[$row['source']] ?? '其他来源';
        $row['module_label'] = $moduleLabels[$row['module']] ?? '其他模块';
        $row['action_label'] = $actionLabels[$row['action']] ?? '其他操作';
        $row['method_label'] = $methodLabels[strtoupper((string)$row['method'])] ?? '其他方式';
        $row['target_type_label'] = $targetTypeLabels[$row['target_type']] ?? '操作对象';
        $row['user_group_label'] = $userGroupLabels[$row['user_group']] ?? '用户';
        $row['level_label'] = $levelLabels[$row['level']] ?? '信息';
        $row['status_label'] = $statusLabels[$row['status']] ?? '未知结果';

        $this->response->throwJson(['success' => true, 'data' => $row]);
    }

    private function delete()
    {
        if (!$this->request->isPost()) {
            $this->response->throwJson(['success' => false, 'message' => '请求方式无效']);
        }
        $this->verifyToken('mirai-logs-manage');

        $ids = $this->request->getArray('ids');
        if (empty($ids)) {
            $singleId = (int)$this->request->get('id', 0);
            if ($singleId > 0) {
                $ids = [$singleId];
            }
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));

        if (empty($ids)) {
            $this->response->throwJson(['success' => false, 'message' => '请选择要删除的日志']);
        }

        try {
            $deleted = MiraiCore_Logs_Service::deleteByIds($ids);
        } catch (Throwable $e) {
            error_log('MiraiCore Logs delete error: ' . $e->getMessage());
            $this->response->throwJson(['success' => false, 'message' => '删除失败，请稍后重试']);
        }

        // 审计日志：记录管理员删除日志的行为
        MiraiCore_Logs_Hook::logEvent(
            'theme_admin',
            'logs',
            'delete_logs',
            "删除操作日志 {$deleted} 条",
            [
                'level' => 'info',
                'status' => 'success',
                'target_type' => 'log',
                'target_id' => count($ids) === 1 ? (string)$ids[0] : ('batch:' . count($ids)),
                'params' => ['ids' => array_slice($ids, 0, 100), 'requested_count' => count($ids)],
                'response' => ['deleted' => $deleted],
            ]
        );

        $this->response->throwJson([
            'success' => true,
            'deleted' => $deleted,
            'message' => "已成功删除 {$deleted} 条日志",
        ]);
    }

    private function clear()
    {
        if (!$this->request->isPost()) {
            $this->response->throwJson(['success' => false, 'message' => '请求方式无效']);
        }
        $this->verifyToken('mirai-logs-manage');

        $days = (int)$this->request->get('days', 30);
        if ($days !== 0) {
            $days = max(1, $days);
        }

        try {
            $deleted = MiraiCore_Logs_Service::clearOldRecords($days);
        } catch (Throwable $e) {
            error_log('MiraiCore Logs clear error: ' . $e->getMessage());
            $this->response->throwJson(['success' => false, 'message' => '清理失败，请稍后重试']);
        }
        $desc = $days === 0 ? "清空全部操作日志（共 {$deleted} 条）" : "清理 {$days} 天前的操作日志（共 {$deleted} 条）";

        MiraiCore_Logs_Hook::logEvent(
            'theme_admin',
            'logs',
            $days === 0 ? 'clear_all_logs' : 'clear_old_logs',
            $desc,
            [
                'level' => 'info',
                'status' => 'success',
                'params' => ['days' => $days],
                'response' => ['deleted' => $deleted],
            ]
        );

        $this->response->throwJson([
            'success' => true,
            'deleted' => $deleted,
            'message' => $desc,
        ]);
    }

    private function deleteFiltered()
    {
        if (!$this->request->isPost()) {
            $this->response->throwJson(['success' => false, 'message' => '请求方式无效']);
        }
        $this->verifyToken('mirai-logs-manage');

        $filters = [
            'source' => trim((string)$this->request->get('source', '')),
            'level' => trim((string)$this->request->get('level', '')),
            'status' => trim((string)$this->request->get('status', '')),
            'errors_only' => $this->request->get('errors_only') === '1' ? 1 : 0,
            'method' => trim((string)$this->request->get('method', '')),
            'module' => trim((string)$this->request->get('module', '')),
            'action' => trim((string)$this->request->get('action_name', '')),
            'uid' => trim((string)$this->request->get('uid', '')),
            'ip' => trim((string)$this->request->get('ip', '')),
            'date_from' => trim((string)$this->request->get('date_from', '')),
            'date_to' => trim((string)$this->request->get('date_to', '')),
            'only_write' => $this->request->get('only_write') === '1' ? 1 : 0,
            'keyword' => trim((string)$this->request->get('keyword', '')),
        ];

        try {
            $deleted = MiraiCore_Logs_Service::deleteByFilter($filters);
        } catch (InvalidArgumentException $e) {
            $this->response->throwJson(['success' => false, 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            error_log('MiraiCore Logs filtered delete error: ' . $e->getMessage());
            $this->response->throwJson(['success' => false, 'message' => '删除失败，请稍后重试']);
        }

        MiraiCore_Logs_Hook::logEvent(
            'theme_admin',
            'logs',
            'delete_filtered_logs',
            "按筛选条件删除操作日志 {$deleted} 条",
            [
                'level' => 'info',
                'status' => 'success',
                'params' => ['filters' => $filters],
                'response' => ['deleted' => $deleted],
            ]
        );

        $this->response->throwJson([
            'success' => true,
            'deleted' => $deleted,
            'message' => "已删除符合条件的 {$deleted} 条日志",
        ]);
    }
}
