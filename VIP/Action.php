<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class MiraiCore_VIP_Action extends Typecho_Widget implements Widget_Interface_Do
{
    public function action()
    {

    }
    
    public static function interceptIndexBegin()
    {

        $request = \Typecho\Request::getInstance();
        $pathInfo = $request->getPathInfo();
        
        if (strpos($pathInfo, '/action/users-edit') !== false && $request->isPost() && $request->get('do') === 'update') {
            try {
                $user = Typecho_Widget::widget('Widget_User');
                if ($user->hasLogin() && $user->pass('administrator', true)) {
                    $uid = intval($request->get('uid', 0));
                    $vipLevel = intval($request->get('vip_level', 0));
                    $vipExpDate = $request->get('vip_exp_date', '');
                    $requestedVipType = (string)$request->get('vip_type', 'formal');
                    $vipType = in_array($requestedVipType, ['normal', 'formal', 'trial'], true) ? $requestedVipType : 'formal';
                    if ($vipType === 'normal' || $vipLevel <= 0) {
                        $vipLevel = 0;
                        $vipExpDate = '';
                        $vipType = 'normal';
                    }

                    if ($vipExpDate !== '' && $vipExpDate !== 'Permanent') {
                        if (!preg_match('/^\d{4}-\d{2}-\d{2}(\s+\d{2}:\d{2}:\d{2})?$/', $vipExpDate)) {
                            return;
                        }
                        $timestamp = strtotime($vipExpDate);
                        if ($timestamp === false) {
                            return;
                        }
                    }

                    if ($vipLevel > 0 && $vipExpDate === '') {
                        $vipExpDate = 'Permanent';
                    }

                    if ($uid > 0) {
                        $db = Typecho_Db::get();
                        $beforeVip = $db->fetchRow($db->select('vip_level', 'vip_exp_date', 'vip_type')->from('table.users')->where('uid = ?', $uid)->limit(1));
                        $vipUpdate = [
                            'vip_level' => $vipLevel,
                            'vip_exp_date' => $vipExpDate,
                            'vip_type' => $vipLevel > 0 ? $vipType : 'normal'
                        ];
                        if ($vipType === 'trial') {
                            $vipUpdate['vip_trial_used'] = 1;
                        }
                        $db->query($db->update('table.users')->rows($vipUpdate)->where('uid = ?', $uid));
                        if (class_exists('MiraiCore_Logs_Hook')) {
                            $changed = !$beforeVip
                                || (int)($beforeVip['vip_level'] ?? 0) !== $vipLevel
                                || (string)($beforeVip['vip_exp_date'] ?? '') !== $vipExpDate
                                || (string)($beforeVip['vip_type'] ?? '') !== $vipUpdate['vip_type'];
                            if ($changed) {
                                MiraiCore_Logs_Hook::addEvent('admin_vip_update', [
                                    'target_uid' => $uid,
                                    'before' => $beforeVip ?: [],
                                    'after' => $vipUpdate,
                                ]);
                            }
                        }
                        if (function_exists('Mirai_vipClearCache')) {
                            Mirai_vipClearCache($uid);
                        }
                    }
                }
            } catch (Exception $e) {
            }
        }
    }

    public static function renderFooter()
    {
        $script = isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '';
        $adminPath = '/' . trim((string)__TYPECHO_ADMIN_DIR__, '/');
        if (stripos($script, $adminPath . '/user.php') !== false) {
            $request = \Typecho\Request::getInstance();
            $uid = intval($request->get('uid', 0));
            if ($uid > 0) {
                try {
                    $themeOptions = \Typecho\Widget::widget('Widget_Options');
                    $themeDir = __TYPECHO_ROOT_DIR__ . '/usr/themes/' . $themeOptions->theme;
                    $functionsFile = $themeDir . '/common/functions.php';
                    if (file_exists($functionsFile)) {
                        require_once $functionsFile;
                    }

                    $db = Typecho_Db::get();
                    $user = $db->fetchRow($db->select('vip_level', 'vip_exp_date', 'vip_type')->from('table.users')->where('uid = ?', $uid));
                    $vipLevel = intval($user['vip_level'] ?? 0);
                    $vipExpDateRaw = (string)($user['vip_exp_date'] ?? '');
                    $expTs = ($vipExpDateRaw !== '' && $vipExpDateRaw !== 'Permanent') ? strtotime($vipExpDateRaw) : false;
                    $isExpiredVip = $vipLevel > 0 && $vipExpDateRaw !== 'Permanent' && (!$expTs || $expTs <= time());
                    
                    if ($isExpiredVip && function_exists('Mirai_vipCheckExpired')) {
                        Mirai_vipCheckExpired($uid);
                        $vipLevel = 0;
                    }
                    $vipExpDate = htmlspecialchars($vipExpDateRaw, ENT_QUOTES);
                    $isOrdinary = $vipLevel <= 0;
                    $vipType = $isOrdinary ? 'normal' : (($user['vip_type'] ?? 'formal') === 'trial' ? 'trial' : 'formal');

                    $vipName1 = function_exists('Mirai_vipGetName') ? Mirai_vipGetName(1) : '一级会员';
                    $vipName2 = function_exists('Mirai_vipGetName') ? Mirai_vipGetName(2) : '二级会员';
                    $vipName3 = function_exists('Mirai_vipGetName') ? Mirai_vipGetName(3) : '三级会员';

                    $enabledLevels = function_exists('Mirai_vipGetEnabledLevels') ? Mirai_vipGetEnabledLevels() : [1, 2, 3];
                    $optionsHtml = '<option value="0" ' . ($isOrdinary ? 'selected' : '') . '>普通用户</option>';
                    $levelNames = [1 => $vipName1, 2 => $vipName2, 3 => $vipName3];
                    foreach ($enabledLevels as $lvl) {
                        $optionsHtml .= '<option value="' . $lvl . '" ' . ($vipLevel === (int)$lvl ? 'selected' : '') . '>' . htmlspecialchars($levelNames[$lvl], ENT_QUOTES, 'UTF-8') . '</option>';
                    }

                    $expDateValue = $vipExpDate;
                    $isPermanent = ($vipExpDate === 'Permanent');
                    $isCustom = !$isPermanent && $vipExpDate !== '';

                    echo '<script>
                    $(document).ready(function() {
                        function calcExpDate(type) {
                            if (type === "" || type === "Permanent") return type;
                            var now = new Date();
                            var map = {
                                "1month": 1,
                                "3month": 3,
                                "6month": 6,
                                "1year": 12,
                                "2year": 24
                            };
                            if (map[type]) {
                                now.setMonth(now.getMonth() + map[type]);
                                var y = now.getFullYear();
                                var m = String(now.getMonth() + 1).padStart(2, "0");
                                var d = String(now.getDate()).padStart(2, "0");
                                var h = String(now.getHours()).padStart(2, "0");
                                var i = String(now.getMinutes()).padStart(2, "0");
                                var s = String(now.getSeconds()).padStart(2, "0");
                                return y + "-" + m + "-" + d + " " + h + ":" + i + ":" + s;
                            }
                            return type;
                        }

                        var vipHtml = \'<ul class="typecho-option"><li><label class="typecho-label">会员等级</label><select name="vip_level">' . $optionsHtml . '</select><p class="description">普通用户不享有会员权益；选择会员等级后才需要设置会员类型和有效期。' . ($isExpiredVip ? '<span style="color:#c00">当前会员已过期，下方显示的到期时间仅为历史记录。</span>' : '') . '</p></li></ul>\' +
                                          \'<ul class="typecho-option" id="mirai_vip_type_wrap"><li><label class="typecho-label">会员类型</label><select name="vip_type"><option value="normal" ' . ($vipType === 'normal' ? 'selected' : '') . '>普通用户</option><option value="formal" ' . ($vipType === 'formal' ? 'selected' : '') . '>正式会员</option><option value="trial" ' . ($vipType === 'trial' ? 'selected' : '') . '>试用会员</option></select><p class="description">普通用户不享有会员权益；正式会员和试用会员仅用于区分用户中心显示及试用状态。</p></li></ul>\' +
                                      \'<ul class="typecho-option" id="mirai_vip_exp_wrap"><li><label class="typecho-label">会员有效期</label><select name="vip_exp_select" id="vip_exp_select"><option value="">不设置</option><option value="Permanent" ' . ($isPermanent ? 'selected' : '') . '>永久有效</option><option value="1month">1个月</option><option value="3month">3个月</option><option value="6month">6个月</option><option value="1year">1年</option><option value="2year">2年</option><option value="custom" ' . ($isCustom ? 'selected' : '') . '>自定义日期</option></select><p class="description">会员有效期仅对正式会员或试用会员生效。</p></li></ul>\' +
                                      \'<ul class="typecho-option" id="vip_exp_custom_wrap" style="display:none;"><li><label class="typecho-label">自定义到期时间</label><input type="text" class="text w-100" name="vip_exp_date_custom" value="' . $expDateValue . '" placeholder="例如：2099-12-31 23:59:59"><p class="description">设置具体的到期时间。</p></li></ul>\' +
                                      \'<input type="hidden" name="vip_exp_date" id="vip_exp_date_hidden" value="' . $expDateValue . '">\';
                        $("form[action*=users-edit]").find(".typecho-option").last().before(vipHtml);

                        var $vipLevel = $("form[action*=users-edit] select[name=vip_level]");
                        var $vipType = $("form[action*=users-edit] select[name=vip_type]");
                        function syncVipState() {
                            var ordinary = $vipLevel.val() === "0";
                            $("#mirai_vip_exp_wrap").toggle(!ordinary);
                            if (ordinary) {
                                $vipType.val("normal");
                                $("#vip_exp_select").val("");
                                $("#vip_exp_date_hidden").val("");
                                $("#vip_exp_custom_wrap").hide();
                            }
                        }
                        $vipLevel.on("change", syncVipState);
                        $vipType.on("change", function() {
                            if ($(this).val() === "normal") {
                                $vipLevel.val("0");
                            } else if ($vipLevel.val() === "0") {
                                var firstLevel = $vipLevel.find("option[value!=0]").first().val();
                                if (firstLevel) $vipLevel.val(firstLevel);
                            }
                            syncVipState();
                        });
                        syncVipState();

                        $("#vip_exp_select").on("change", function() {
                            var val = $(this).val();
                            if (val === "custom") {
                                $("#vip_exp_custom_wrap").show();
                                $("#vip_exp_date_hidden").val($("#vip_exp_custom_wrap input[name=vip_exp_date_custom]").val());
                            } else {
                                $("#vip_exp_custom_wrap").hide();
                                $("#vip_exp_date_hidden").val(calcExpDate(val));
                            }
                        });

                        $("#vip_exp_custom_wrap input[name=vip_exp_date_custom]").on("input", function() {
                            $("#vip_exp_date_hidden").val($(this).val());
                        });

                        if ($("#vip_exp_select").val() === "custom") {
                            $("#vip_exp_custom_wrap").show();
                        }
                    });
                    </script>';
                } catch (Exception $e) {
                }
            }
        } elseif (stripos($script, $adminPath . '/manage-users.php') !== false) {
            try {
                echo '<script>
                $(document).ready(function() {
                    var $table = $(".typecho-list-table");
                    
                    // 防止重复执行
                    if ($table.find(".mirai-vip-col").length > 0) return;
                    
                    var $colgroup = $table.find("colgroup");
                    var $thead = $table.find("thead tr");
                    var uids = [];
                    
                    // 一次性遍历tbody收集uids并添加占位td
                    $table.find("tbody tr").each(function() {
                        var idStr = $(this).attr("id");
                        if (idStr && idStr.indexOf("user-") === 0) {
                            uids.push(idStr.replace("user-", ""));
                            $(this).append("<td class=\'mirai-vip-td mirai-vip-loading\'>加载中...</td>");
                        }
                    });
                    
                    // 无用户数据时直接返回
                    if (uids.length === 0) return;
                    
                    // 调整列宽并添加会员等级列
                    var $cols = $colgroup.find("col");
                    var hasBalanceCol = $(".typecho-list-table").find(".mirai-balance-col").length > 0;

                    if ($cols.length >= 6) {
                        if (hasBalanceCol) {
                            $cols.eq(2).attr("width", "18%");
                        } else {
                            $cols.eq(2).attr("width", "25%");
                        }
                    }
                    $colgroup.append("<col width=\'" + (hasBalanceCol ? "11%" : "12%") + "\' class=\'mirai-vip-col\'/>");
                    $thead.append("<th class=\'mirai-vip-th\'>会员等级</th>");
                    
                    // 添加样式
                    if (!$("#mirai-vip-style").length) {
                        $("head").append("<style id=\'mirai-vip-style\'>\
                            .mirai-vip-td { white-space: nowrap; }\
                            .mirai-vip-name { color: #ff6600; font-weight: bold; }\
                            .mirai-vip-exp { color: #999; font-size: 12px; }\
                            table.typecho-list-table { table-layout: fixed; width: 100%; }\
                            table.typecho-list-table th, table.typecho-list-table td { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }\
                        </style>");
                    }
                    
                    // 发送AJAX请求
                    var apiUrl = "' . \Typecho\Common::url('index.php', \Typecho\Widget::widget('Widget_Options')->rootUrl) . '";
                    apiUrl += (apiUrl.indexOf("?") === -1 ? "?" : "&") + "mirai_api=get_users_vip";
                    var apiToken = "' . \Typecho\Widget::widget('Widget_Security')->getToken('api') . '";
                    
                    $.ajax({
                        url: apiUrl,
                        type: "POST",
                        data: { _ajax: 1, uids: uids.join(","), token: apiToken },
                        dataType: "json",
                        success: function(res) {
                            if (res && res.success && res.data) {
                                $table.find("tbody tr").each(function() {
                                    var idStr = $(this).attr("id");
                                    if (idStr && idStr.indexOf("user-") === 0) {
                                        var uid = idStr.replace("user-", "");
                                        var v = res.data[uid];
                                        var $td = $(this).find(".mirai-vip-loading");
                                        
                                        if (v && v.level > 0) {
                                            var expText = v.exp === "Permanent" ? "永久" : (v.exp ? v.exp : "未知");
                                            if (v.expired) {
                                                expText += "（已过期）";
                                            }
                                            var levelNames = ["", "一级会员", "二级会员", "三级会员"];
                                            var vName = v.name || levelNames[v.level] || ("会员 " + v.level);
                                            var typeText = v.type === "trial" ? "试用会员" : "正式会员";
                                            $td.html("<span class=\'mirai-vip-name\'>" + typeText + " · " + vName + "</span><br><span class=\'mirai-vip-exp\'>" + expText + "</span>");
                                        } else {
                                            $td.text("普通用户");
                                        }
                                        $td.removeClass("mirai-vip-loading");
                                    }
                                });
                            } else {
                                $table.find(".mirai-vip-loading").text("-").removeClass("mirai-vip-loading");
                            }
                        },
                        error: function() {
                            $table.find(".mirai-vip-loading").text("-").removeClass("mirai-vip-loading");
                        }
                    });
                });
                </script>';
            } catch (Exception $e) {
            }
        }

        if (stripos($script, $adminPath . '/write-post.php') !== false || stripos($script, $adminPath . '/write-page.php') !== false) {
            try {
                $themeOptions = \Typecho\Widget::widget('Widget_Options');
                $themeDir = __TYPECHO_ROOT_DIR__ . '/usr/themes/' . $themeOptions->theme;
                $functionsFile = $themeDir . '/common/functions.php';
                if (file_exists($functionsFile)) {
                    require_once $functionsFile;
                }

                $enabledLevels = function_exists('Mirai_vipGetEnabledLevels') ? Mirai_vipGetEnabledLevels() : [1, 2, 3];
                $enabledJson = json_encode($enabledLevels);

                echo '<script>
                $(document).ready(function() {
                    var enabledLevels = ' . $enabledJson . ';
                    $("#custom-field .fields .field").each(function() {
                        var $nameInput = $(this).find("input[name^=fieldNames]");
                        if (!$nameInput.length) return;
                        var fname = $nameInput.val();
                        var match = fname.match(/^pay_vip_(\d+)_price$/);
                        if (!match) return;
                        var lvl = parseInt(match[1], 10);
                        if (enabledLevels.indexOf(lvl) === -1) {
                            $(this).hide();
                        }
                    });
                });
                </script>';
            } catch (Exception $e) {
            }
        }
    }
}
