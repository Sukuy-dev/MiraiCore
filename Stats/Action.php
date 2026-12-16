<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class MiraiCore_Stats_Action extends Typecho_Widget implements Widget_Interface_Do
{
    public function action()
    {
        $do = $this->request->get('do', 'view');
        switch ($do) {
            case 'view':
                $this->handleView();
                break;
            case 'clear':
                $this->handleClear();
                break;
            default:
                $this->response->throwJson(['success' => false, 'message' => 'Unknown action']);
        }
    }

    private function checkToken($suffix, $token)
    {
        $expected = Typecho_Widget::widget('Widget_Security')->getToken($suffix);
        $valid = function_exists('hash_equals') ? hash_equals($expected, (string)$token) : ($expected === (string)$token);
        return $token !== '' && $valid;
    }

    private function handleView()
    {
        try {
            if (!$this->checkToken('mirai-stats', $this->request->get('token'))) {
                $this->response->throwJson(['success' => false]);
            }
            if ($this->request->get('_ajax') !== '1') {
                $this->response->throwJson(['success' => false]);
            }

            $cid = intval($this->request->get('cid', 0));
            $ip = (string)$this->request->getIp();
            $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string)$_SERVER['HTTP_USER_AGENT'] : '';

            $ok = MiraiCore_Stats_Service::recordView($cid, $ip, $ua);
            $this->response->throwJson(['success' => $ok]);
        } catch (Exception $e) {
            $this->response->throwJson(['success' => false]);
        }
    }

    private function handleClear()
    {
        try {
            $user = Typecho_Widget::widget('Widget_User');
            if (!$user->pass('administrator', true)) {
                $this->response->throwJson(['success' => false, 'message' => '无权限']);
            }
            if (!$this->checkToken('mirai-stats-clear', $this->request->get('_token'))) {
                $this->response->throwJson(['success' => false, 'message' => 'Token 验证失败']);
            }

            $days = intval($this->request->get('days', 365));
            if ($days !== 0) {
                $days = max(1, $days);
            }
            $deleted = MiraiCore_Stats_Service::clearOldRecords($days);
            $this->response->throwJson(['success' => true, 'deleted' => $deleted]);
        } catch (Exception $e) {
            $this->response->throwJson(['success' => false, 'message' => $e->getMessage()]);
        }
    }
}
