<?php
/**
 * 话费代充平台核心接口 (修复版)
 * 修复了 confirm_pay 更新时间字段导致的报错
 */
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
date_default_timezone_set('PRC');

// --- 数据库配置 (如果你的密码不是root，请在这里修改) ---
$host = '127.0.0.1';
$db   = 'charge_sys';
$user = 'root';
$pass = 'root'; 

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (Exception $e) {
    // 如果连接失败，直接返回JSON错误，而不是崩溃
    res(0, '数据库连接失败: ' . $e->getMessage());
}

$action = $_REQUEST['action'] ?? '';

// --- 辅助函数 ---
function res($code, $msg, $data=[]) {
    echo json_encode(['code'=>$code, 'msg'=>$msg, 'data'=>$data]); exit;
}
function maskPhone($phone) {
    return substr_replace($phone, '****', 3, 4);
}

// 全局异常拦截：防止报错导致 undefined
try {
    switch ($action) {
        // ================= 用户端业务 =================
        
        // 获取套餐
        case 'get_packages':
            $stmt = $pdo->query("SELECT * FROM packages WHERE is_active=1 ORDER BY sort DESC, id ASC");
            res(1, 'ok', $stmt->fetchAll());
            break;

        // 获取收款码
        case 'get_payment_info':
            $stmt = $pdo->query("SELECT * FROM settings");
            res(1, 'ok', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
            break;

        // 提交订单
        case 'submit_order':
            $phone = $_POST['phone'] ?? '';
            $pkgId = $_POST['package_id'] ?? 0;
            $remark = $_POST['remark'] ?? ''; 

            if(!preg_match("/^1[3-9]\d{9}$/", $phone)) res(0, '手机号格式错误');
            
            $pkg = $pdo->prepare("SELECT * FROM packages WHERE id=?");
            $pkg->execute([$pkgId]);
            $p = $pkg->fetch();
            if(!$p) res(0, '套餐不存在');

            $orderNo = date('YmdHis') . rand(1000,9999);
            // 修正：确保字段与数据库完全一致
            $sql = "INSERT INTO orders (order_no, user_phone, package_id, package_snapshot, gift_type_snapshot, pay_amount, user_remark, status) VALUES (?, ?, ?, ?, ?, ?, ?, 0)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$orderNo, $phone, $pkgId, $p['name'], $p['gift_type'], $p['price'], $remark]);
            
            res(1, '下单成功', ['order_no'=>$orderNo]);
            break;

        // 上传凭证
        case 'upload_proof':
            if(empty($_FILES['file'])) res(0, '无文件');
            $dir = 'uploads/';
            if(!is_dir($dir)) mkdir($dir, 0777, true);
            $path = $dir . date('Ymd_His_') . rand(100,999) . '.' . pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION);
            if(move_uploaded_file($_FILES['file']['tmp_name'], $path)) {
                res(1, 'ok', ['url'=>$path]);
            } else {
                res(0, '上传失败，请检查文件夹权限');
            }
            break;

        // 确认付款 (核心修复点)
        case 'confirm_pay':
            $no = $_POST['order_no'];
            $img = $_POST['img'];
            
            if(!$no) res(0, '订单号缺失');

            // 修正：移除了 'updated_at=NOW()'，因为数据库里没建这个字段，会导致报错
            $sql = "UPDATE orders SET status=1, pay_proof_img=? WHERE order_no=? AND status=0";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$img, $no]);
            
            if($stmt->rowCount() > 0) {
                res(1, '提交成功');
            } else {
                // 如果影响行数为0，可能是订单号不对，或者状态已经不是0了
                res(0, '提交失败：订单不存在或已提交过');
            }
            break;

        // 查询订单
        case 'check_order':
            $phone = $_POST['phone'];
            $no = $_POST['order_no'];
            $stmt = $pdo->prepare("SELECT order_no, status, pay_amount, package_snapshot, created_at FROM orders WHERE user_phone=? AND order_no=?");
            $stmt->execute([$phone, $no]);
            $order = $stmt->fetch();
            if($order) res(1, 'ok', $order);
            else res(0, '未查询到订单');
            break;

        // ================= 管理员业务 =================

        // 登录
        case 'admin_login':
            $u = $_POST['username']; $p = $_POST['password'];
            $stmt = $pdo->prepare("SELECT id, username FROM admins WHERE username=? AND password=?");
            $stmt->execute([$u, md5($p)]);
            $admin = $stmt->fetch();
            if($admin) {
                $pdo->prepare("UPDATE admins SET last_login=NOW() WHERE id=?")->execute([$admin['id']]);
                res(1, '登录成功', $admin);
            }
            res(0, '账号密码错误');
            break;

        // 订单列表
        case 'admin_list_orders':
            $where = ["1=1"];
            $params = [];
            
            if(!empty($_POST['phone'])) { 
                $where[] = "user_phone LIKE ?"; $params[] = "%".$_POST['phone']."%"; 
            }
            if(!empty($_POST['status']) && $_POST['status']!=='all') { 
                $where[] = "status = ?"; $params[] = $_POST['status']; 
            }
            if(!empty($_POST['start_date'])) { 
                $where[] = "created_at >= ?"; $params[] = $_POST['start_date']." 00:00:00"; 
            }
            if(!empty($_POST['end_date'])) { 
                $where[] = "created_at <= ?"; $params[] = $_POST['end_date']." 23:59:59"; 
            }

            $sql = "SELECT * FROM orders WHERE " . implode(" AND ", $where) . " ORDER BY id DESC LIMIT 100";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $list = $stmt->fetchAll();

            foreach($list as &$row) {
                $row['user_phone_masked'] = maskPhone($row['user_phone']);
            }
            res(1, 'ok', $list);
            break;

        // 确认收款
        case 'admin_verify_pay':
            $id = $_POST['id'];
            $stmt = $pdo->prepare("UPDATE orders SET status=2, pay_time=NOW() WHERE id=? AND status=1");
            $stmt->execute([$id]);
            res(1, '已确认收款');
            break;

        // 充值完成
        case 'admin_complete_recharge':
            $id = $_POST['id'];
            $channel = $_POST['channel'];
            $amount = $_POST['actual_pay'];
            $member = $_POST['member_account'] ?? '';
            $remark = $_POST['admin_remark'] ?? '';

            $sql = "UPDATE orders SET status=3, recharge_channel=?, actual_pay=?, member_account=?, admin_remark=?, recharge_time=NOW() WHERE id=?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$channel, $amount, $member, $remark, $id]);
            res(1, '订单已完成');
            break;

        // 数据统计
        case 'admin_stats':
            $type = $_POST['type'] ?? 'day';
            $dateCondition = "";
            
            if($type == 'day') $dateCondition = "DATE(created_at) = CURDATE()";
            if($type == 'week') $dateCondition = "YEARWEEK(created_at, 1) = YEARWEEK(NOW(), 1)";
            if($type == 'month') $dateCondition = "DATE_FORMAT(created_at, '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m')";

            $sql1 = "SELECT COUNT(*) as count, SUM(pay_amount) as amount FROM orders WHERE status=3 AND $dateCondition";
            $overview = $pdo->query($sql1)->fetch();

            $sql2 = "SELECT package_snapshot as name, COUNT(*) as value FROM orders WHERE status=3 AND $dateCondition GROUP BY package_snapshot";
            $pkgStats = $pdo->query($sql2)->fetchAll();

            $sql3 = "SELECT gift_type_snapshot as type, COUNT(*) as count FROM orders WHERE status=3 AND $dateCondition GROUP BY gift_type_snapshot";
            $giftStats = $pdo->query($sql3)->fetchAll();

            res(1, 'ok', ['overview'=>$overview, 'pkg'=>$pkgStats, 'gift'=>$giftStats]);
            break;

        // 配置管理
        case 'admin_save_pkg':
            $name=$_POST['name']; $price=$_POST['price']; $type=$_POST['gift_type'];
            $active=$_POST['is_active']; $id=$_POST['id']??0;
            if($id) {
                $sql = "UPDATE packages SET name=?, price=?, gift_type=?, is_active=? WHERE id=?";
                $pdo->prepare($sql)->execute([$name, $price, $type, $active, $id]);
            } else {
                $sql = "INSERT INTO packages (name, price, gift_type, is_active) VALUES (?, ?, ?, ?)";
                $pdo->prepare($sql)->execute([$name, $price, $type, $active]);
            }
            res(1, '保存成功');
            break;
        
        case 'admin_save_settings':
            foreach($_POST as $k=>$v) {
                $pdo->prepare("REPLACE INTO settings VALUES (?, ?)")->execute([$k, $v]);
            }
            res(1, '保存成功');
            break;

        case 'admin_add_admin':
            $u = $_POST['username']; $p = md5($_POST['password']);
            try {
                $pdo->prepare("INSERT INTO admins (username, password) VALUES (?, ?)")->execute([$u, $p]);
                res(1, '添加成功');
            } catch(Exception $e) { res(0, '账号已存在'); }
            break;

        default:
            // 如果 action 为空，不做处理
            break;
    }
} catch (Exception $e) {
    // 关键：捕捉所有 SQL 错误并返回给前端，而不是返回 undefined
    res(0, '系统错误: ' . $e->getMessage());
}
?>