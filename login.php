<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth.php';
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

$user = ame_current_user();
if ($user) {
    header('Location: ' . ame_app_url('index.php'));
    exit;
}

$pdo = ame_db();
$adminExists = (bool) $pdo->query("SELECT 1 FROM user_assignments ua JOIN roles r ON r.id = ua.role_id JOIN users u ON u.id = ua.user_id WHERE r.code = 'SYSTEM_ADMIN' AND ua.is_active = 1 AND u.status = 'active' LIMIT 1")->fetchColumn();
$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!ame_verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Your sign-in request expired. Refresh the page and try again.';
    } else {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $stmt = $pdo->prepare('SELECT id, password_hash, status FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $account = $stmt->fetch();
        if (!$account || $account['status'] !== 'active' || !password_verify($password, $account['password_hash'])) {
            $error = 'Email or password is incorrect.';
        } else {
            $assignment = $pdo->prepare('SELECT 1 FROM user_assignments WHERE user_id = :user_id AND is_active = 1 AND (active_from IS NULL OR active_from <= CURDATE()) AND (active_to IS NULL OR active_to >= CURDATE()) LIMIT 1');
            $assignment->execute(['user_id' => $account['id']]);
            if (!$assignment->fetchColumn()) {
                $error = 'This account has no active role assignment. Contact the System Administrator.';
            } else {
                ame_start_session();
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int) $account['id'];
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id')->execute(['id' => $account['id']]);
                header('Location: ' . ame_app_url('index.php'));
                exit;
            }
        }
    }
}

$csrf = ame_csrf_token();
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>AME-SMS | Eswatini School Management</title>
    <script defer src="<?php echo htmlspecialchars(ame_app_url('assets/pwa-register.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
    <style>
        :root { --ame-navy:#0A2540; --ame-green:#0B5D3B; --ame-gold:#C59B27; }
        * { box-sizing:border-box; }
        body.login-page { margin:0; min-height:100vh; background:#f1f5f9; color:#0f172a; font-family:'DM Sans',sans-serif; }
        .login-shell { min-height:100vh; display:grid; grid-template-columns:minmax(0,1.08fr) minmax(420px,.92fr); }
        .login-brand { position:relative; overflow:hidden; display:flex; flex-direction:column; justify-content:space-between; min-height:100vh; padding:48px; color:#fff; background:radial-gradient(circle at 18% 20%,rgba(11,93,59,.38),transparent 38%),linear-gradient(145deg,var(--ame-navy) 0%,#092a3b 58%,#071d32 100%); }
        .login-brand:after { content:''; position:absolute; width:520px; height:520px; right:-210px; bottom:-260px; border:1px solid rgba(255,255,255,.09); border-radius:50%; }
        .login-brand-top,.login-brand-copy,.login-brand-foot { position:relative; z-index:2; }
        .login-brand-top { display:flex; align-items:center; justify-content:space-between; gap:24px; }
        .login-wordmark { display:flex; align-items:center; gap:12px; font-family:'Manrope',sans-serif; font-weight:800; letter-spacing:.02em; }
        .login-wordmark span { color:#86efac; font-size:12px; }
        .login-brand-logos { display:flex; align-items:center; gap:10px; border:1px solid rgba(255,255,255,.13); border-radius:999px; background:rgba(255,255,255,.08); padding:8px 12px; }
        .login-brand-logos img { width:38px; height:38px; object-fit:contain; }
        .login-brand-copy { max-width:620px; }
        .login-brand-copy p { margin:0 0 14px; color:#86efac; font-size:12px; font-weight:800; letter-spacing:.16em; text-transform:uppercase; }
        .login-brand-copy h1 { margin:0; max-width:560px; font-family:'Manrope',sans-serif; font-size:48px; line-height:1.08; letter-spacing:0; }
        .login-brand-copy div { max-width:520px; margin-top:18px; color:#cbd5e1; font-size:16px; line-height:1.7; }
        .login-brand-foot { color:#94a3b8; font-size:12px; }
        .login-form-panel { display:flex; align-items:center; justify-content:center; min-height:100vh; padding:48px 56px; background:#f8fafc; }
        .login-card { width:100%; max-width:440px; }
        .login-card h2 { margin:8px 0 8px; font-family:'Manrope',sans-serif; font-size:32px; line-height:1.15; }
        .login-card .intro { margin:0 0 28px; color:#64748b; font-size:14px; line-height:1.6; }
        .login-field { display:block; margin-top:16px; color:#334155; font-size:13px; font-weight:700; }
        .login-field input { width:100%; margin-top:7px; border:1px solid #cbd5e1; border-radius:8px; background:#fff; padding:12px 14px; color:#0f172a; font:600 14px 'DM Sans',sans-serif; outline:none; }
        .login-field input:focus { border-color:var(--ame-green); box-shadow:0 0 0 3px rgba(11,93,59,.12); }
        .login-submit { width:100%; margin-top:22px; border:0; border-radius:8px; background:var(--ame-green); padding:13px 16px; color:#fff; font:800 14px 'DM Sans',sans-serif; cursor:pointer; }
        .login-submit:hover { background:#094b30; }
        @media (max-width:900px) { .login-shell{grid-template-columns:1fr}.login-brand{display:none}.login-form-panel{min-height:100vh;padding:32px 20px}.login-card h2{font-size:28px} }
    </style>
</head>
<body class="login-page">
    <main class="login-shell">
        <section class="login-brand">
            <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                <div class="absolute inset-0 bg-[radial-gradient(ellipse_at_18%_22%,rgba(13,111,76,0.42),transparent_44%),linear-gradient(145deg,#0A2540_12%,#092a3b_58%,#071d32)]"></div>
                <div class="absolute -left-20 top-1/4 h-96 w-96 rounded-full border border-white/10"></div>
                <div class="absolute -left-8 top-[30%] h-72 w-72 rounded-full border border-emerald-300/10"></div>
                <img src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-methodist-episcopal.svg'), ENT_QUOTES, 'UTF-8'); ?>" alt="" class="absolute -left-20 top-[30%] w-[25rem] -rotate-12 opacity-[0.075] blur-[0.3px]">
                <img src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-schools-board.png'), ENT_QUOTES, 'UTF-8'); ?>" alt="" class="absolute -right-32 bottom-[-5rem] w-[29rem] rotate-12 opacity-[0.08] blur-[0.3px]">
                <div class="absolute inset-0 bg-gradient-to-r from-[#0A2540]/15 via-transparent to-[#0A2540]/45"></div>
            </div>
            <div class="login-brand-top">
                <div class="login-wordmark">AME-SMS <span>ESWATINI</span></div>
                <div class="flex items-center gap-3 rounded-full border border-white/15 bg-white/10 px-4 py-2 backdrop-blur-sm">
                    <img src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-methodist-episcopal.svg'), ENT_QUOTES, 'UTF-8'); ?>" alt="African Methodist Episcopal Church" class="h-12 w-10 object-contain">
                    <span class="h-8 w-px bg-white/20"></span>
                    <img src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-schools-board.png'), ENT_QUOTES, 'UTF-8'); ?>" alt="AME Schools Board" class="h-14 w-12 object-contain">
                </div>
            </div>
            <div class="login-brand-copy">
                <p class="text-xs font-bold uppercase tracking-[.18em] text-emerald-300">AME Schools Board • Eswatini</p>
                <h1 class="mt-4 text-4xl leading-tight" style="font-family:'Manrope',sans-serif">One clear view of every learner, teacher and school.</h1>
                <p class="mt-5 max-w-md text-sm leading-6 text-slate-200">Academic records, attendance, staff, reporting and school oversight in one secure system.</p>
            </div>
            <p class="login-brand-foot">African Methodist Episcopal Schools Board <span style="color:#86efac;margin:0 8px">•</span> 18th Episcopal District</p>
        </section>
        <section class="login-form-panel">
            <div class="login-card">
                <p class="text-xs font-bold uppercase tracking-widest text-emerald-800">18th Episcopal District • Eswatini</p>
                <h2 class="mt-3 text-2xl font-bold" style="font-family:'Manrope',sans-serif">Welcome to AME-SMS</h2>
                <p class="mt-2 text-sm text-slate-600">Sign in with the account assigned by your school.</p>
                <?php if (!$adminExists): ?>
                    <div class="mt-6 rounded-md border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
                        No administrator account exists yet. <a class="font-bold underline" href="<?php echo htmlspecialchars(ame_app_url('setup.php'), ENT_QUOTES, 'UTF-8'); ?>">Set up the first System Administrator</a> to begin.
                    </div>
                <?php endif; ?>
                <?php if ($error !== ''): ?>
                    <div role="alert" class="mt-6 rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <form method="post" class="mt-7 space-y-4">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                    <label class="login-field">Email
                        <input required type="email" name="email" autocomplete="username" value="<?php echo htmlspecialchars($email, ENT_QUOTES, 'UTF-8'); ?>" class="mt-1.5 w-full rounded-md border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-700/20">
                    </label>
                    <label class="login-field">Password
                        <input required type="password" name="password" autocomplete="current-password" class="mt-1.5 w-full rounded-md border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-700/20">
                    </label>
                    <button class="login-submit">Sign In </button>
                </form>
            </div>
        </section>
    </main>
</body>
</html>
