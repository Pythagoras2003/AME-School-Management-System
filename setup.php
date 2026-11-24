<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

$pdo = ame_db();
$adminExists = (bool) $pdo->query("SELECT 1 FROM user_assignments ua JOIN roles r ON r.id = ua.role_id JOIN users u ON u.id = ua.user_id WHERE r.code = 'SYSTEM_ADMIN' AND ua.is_active = 1 AND u.status = 'active' LIMIT 1")->fetchColumn();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$adminExists) {
    if (!ame_verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Your setup request expired. Refresh the page and try again.';
    } else {
        $firstName = trim((string) ($_POST['first_name'] ?? ''));
        $lastName = trim((string) ($_POST['last_name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');

        if ($firstName === '' || $lastName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter your name and a valid email address.';
        } elseif (strlen($password) < 12 || $password !== $confirm) {
            $error = 'Use a matching password of at least 12 characters.';
        } else {
            try {
                $pdo->beginTransaction();
                $userStmt = $pdo->prepare('INSERT INTO users (email, password_hash, first_name, last_name, status) VALUES (:email, :password_hash, :first_name, :last_name, \'active\')');
                $userStmt->execute([
                    'email' => $email,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                ]);
                $userId = (int) $pdo->lastInsertId();
                $assignment = $pdo->prepare("INSERT INTO user_assignments (user_id, role_id, school_id, is_active) SELECT :user_id, id, NULL, 1 FROM roles WHERE code = 'SYSTEM_ADMIN'");
                $assignment->execute(['user_id' => $userId]);
                $pdo->commit();
                ame_start_session();
                session_regenerate_id(true);
                $_SESSION['user_id'] = $userId;
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                header('Location: ' . ame_app_url('index.php'));
                exit;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Administrator setup failed. The email may already be registered.';
            }
        }
    }
}
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>First Administrator Setup | AME-SMS</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-100 p-6 text-slate-900">
    <main class="mx-auto mt-10 max-w-lg rounded-lg border border-slate-200 bg-white p-7 shadow-sm">
        <p class="text-xs font-bold uppercase tracking-widest text-emerald-800">AME-SMS setup</p>
        <h1 class="mt-2 text-2xl font-bold">Create the first System Administrator</h1>
        <?php if ($adminExists): ?>
            <p class="mt-5 text-sm text-slate-700">Administrator setup is closed because an active System Administrator already exists. <a class="font-bold text-emerald-800 underline" href="<?php echo htmlspecialchars(ame_app_url('login.php'), ENT_QUOTES, 'UTF-8'); ?>">Go to sign in</a>.</p>
        <?php else: ?>
            <p class="mt-2 text-sm text-slate-600">This one-time setup is available only until the first administrator account is created.</p>
            <?php if ($error !== ''): ?><div role="alert" class="mt-4 rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
            <form method="post" class="mt-6 space-y-4">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(ame_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                <div class="grid grid-cols-2 gap-3">
                    <label class="text-sm font-semibold">First name<input required name="first_name" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                    <label class="text-sm font-semibold">Last name<input required name="last_name" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                </div>
                <label class="block text-sm font-semibold">Email<input required type="email" name="email" autocomplete="username" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                <label class="block text-sm font-semibold">Password<input required type="password" name="password" minlength="12" autocomplete="new-password" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                <label class="block text-sm font-semibold">Confirm password<input required type="password" name="confirm_password" minlength="12" autocomplete="new-password" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                <button class="w-full rounded-md bg-emerald-800 px-4 py-2.5 text-sm font-bold text-white">Create administrator</button>
            </form>
        <?php endif; ?>
    </main>
</body>
</html>
