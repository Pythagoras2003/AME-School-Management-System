<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth.php';
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

$user = ame_current_user();
if (!$user) {
    header('Location: ' . ame_app_url('login.php'));
    exit;
}
if (empty($user['must_change_password'])) {
    header('Location: ' . ame_app_url('index.php'));
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!ame_verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Your request expired. Refresh and try again.';
    } else {
        $password = (string) ($_POST['password'] ?? '');
        $confirmation = (string) ($_POST['confirm_password'] ?? '');
        if (strlen($password) < 12 || $password !== $confirmation) {
            $error = 'Use at least 12 characters and make sure both password fields match.';
        } else {
            $pdo = ame_db();
            $stmt = $pdo->prepare('UPDATE users SET password_hash = :password_hash, must_change_password = 0 WHERE id = :id');
            $stmt->execute(['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'id' => (int) $user['id']]);
            $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at) VALUES (:school_id, :actor_id, :action_code, :entity_type, :entity_id, :outcome, :metadata, NOW())')->execute([
                'school_id' => $user['school_id'] ? (int) $user['school_id'] : null,
                'actor_id' => (int) $user['id'],
                'action_code' => 'password_changed',
                'entity_type' => 'user',
                'entity_id' => (string) $user['id'],
                'outcome' => 'success',
                'metadata' => json_encode(['reason' => 'first_login'], JSON_THROW_ON_ERROR),
            ]);
            header('Location: ' . ame_app_url('index.php'));
            exit;
        }
    }
}
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Set your password | AME-SMS</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
</head>
<body class="min-h-screen bg-slate-100 p-6 text-slate-900" style="font-family:'DM Sans',sans-serif">
    <main class="mx-auto mt-12 max-w-md rounded-lg border border-slate-200 bg-white p-7 shadow-sm">
        <p class="text-xs font-bold uppercase tracking-widest text-emerald-800">AME-SMS account security</p>
        <h1 class="mt-3 text-2xl font-bold" style="font-family:'Manrope',sans-serif">Choose your password</h1>
        <p class="mt-2 text-sm text-slate-600">Your account was created with a temporary password. Set a personal password before continuing.</p>
        <?php if ($error !== ''): ?><div role="alert" class="mt-5 rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
        <form method="post" class="mt-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(ame_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
            <label class="block text-sm font-semibold">New password<input required type="password" name="password" minlength="12" autocomplete="new-password" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2.5"></label>
            <label class="block text-sm font-semibold">Confirm password<input required type="password" name="confirm_password" minlength="12" autocomplete="new-password" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2.5"></label>
            <button class="w-full rounded-md bg-emerald-800 px-4 py-2.5 text-sm font-bold text-white hover:bg-emerald-900">Save personal password</button>
        </form>
    </main>
</body>
</html>
