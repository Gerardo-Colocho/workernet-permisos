<?php
// login.php
session_start();
require_once __DIR__ . '/config/db.php';

if (isset($_SESSION['usuario']['id'])) {
    header("Location: index.php");
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $correo   = trim($_POST['correo'] ?? '');
    $password = (string) ($_POST['password'] ?? '');

    if ($correo === '' || $password === '') {$error = "Ingresa tu correo institucional y contraseña.";
    } else {
        $stmt =$pdo->prepare("SELECT * FROM usuarios WHERE correo = ? LIMIT 1");
        $stmt->execute([$correo]);
        $usuario =$stmt->fetch();

        $claveGuardada = (string) ($usuario['password'] ?? '');$valido = false;

        if ($usuario &&$claveGuardada !== '') {
            if (password_verify($password, $claveGuardada)) {$valido = true;
            } elseif (hash_equals($claveGuardada, $password)) {$valido = true;
            }
        }

        if ($valido) {
            unset($usuario['password']);
            $_SESSION['usuario'] =$usuario;
            header("Location: index.php");
            exit;
        } else {
            $error = "Credenciales incorrectas. Verifica tu correo o contraseña.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WORKERNET · Acceso Institucional</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        body {
            min-height: 100vh;
            background: linear-gradient(135deg, #0b2240 0%, #163d73 60%, #1f559c 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
        }
        .login-card {
            max-width: 440px;
            width: 100%;
            border: none;
            border-radius: 16px;
            box-shadow: 0 20px 45px rgba(0, 0, 0, 0.35);
            overflow: hidden;
        }
        .login-header {
            background-color: #091b33;
            color: #fff;
            padding: 2rem 1.75rem 1.5rem;
            text-align: center;
            border-bottom: 3px solid #2b7de9;
        }
        .demo-pill {
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .demo-pill:hover {
            transform: translateY(-1px);
            background-color: #e9f2ff !important;
        }
    </style>
</head>
<body class="p-3">

<div class="card login-card bg-white">
    <div class="login-header">
        <div class="mb-2">
            <span class="badge bg-primary bg-opacity-25 text-info border border-info px-3 py-1">
                SISTEMA INTEGRADO WORKERNET
            </span>
        </div>
        <h4 class="fw-bold mb-1">CONACYT</h4>
        <p class="small text-white-50 mb-0">Módulo de Gestión de Permisos y Licencias</p>
    </div>

    <div class="card-body p-4">
        <?php if ($error): ?>
            <div class="alert alert-danger py-2 small">
                <i class="bi bi-exclamation-triangle-fill me-1"></i> <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="login.php" autocomplete="off">
            <div class="mb-3">
                <label class="form-label small fw-semibold text-secondary">Correo Institucional</label>
                <div class="input-group">
                    <span class="input-group-text bg-light"><i class="bi bi-envelope"></i></span>
                    <input type="email" id="correo" name="correo" class="form-control"
                           placeholder="usuario@conacyt.gob.sv" required>
                </div>
            </div>

            <div class="mb-4">
                <label class="form-label small fw-semibold text-secondary">Contraseña</label>
                <div class="input-group">
                    <span class="input-group-text bg-light"><i class="bi bi-lock"></i></span>
                    <input type="password" id="password" name="password" class="form-control"
                           placeholder="••••••••" required>
                </div>
            </div>

            <button type="submit" class="btn btn-primary w-100 fw-semibold py-2">
                <i class="bi bi-box-arrow-in-right me-1"></i> Iniciar Sesión
            </button>
        </form>

        <hr class="my-4">

        <div class="small text-muted mb-2 fw-semibold">
            <i class="bi bi-person-badge me-1"></i> Accesos de demostración (clic para rellenar):
        </div>
        <div class="d-grid gap-2">
            <button type="button" class="btn btn-sm btn-light border text-start demo-pill"
                    onclick="llenar('gerardo.colocho@conacyt.gob.sv')">
                <strong>Empleado:</strong> Gerardo Colocho <span class="text-muted">(TI)</span>
            </button>
            <button type="button" class="btn btn-sm btn-light border text-start demo-pill"
                    onclick="llenar('jaime.perez@conacyt.gob.sv')">
                <strong>Jefe de Unidad:</strong> Lic. Jaime Pérez <span class="text-muted">(TI)</span>
            </button>
            <button type="button" class="btn btn-sm btn-light border text-start demo-pill"
                    onclick="llenar('ana.martinez@conacyt.gob.sv')">
                <strong>Desarrollo Humano:</strong> Licda. Ana Martínez <span class="text-muted">(RRHH)</span>
            </button>
        </div>
    </div>
</div>

<script>
function llenar(correo) {
    document.getElementById('correo').value = correo;
    document.getElementById('password').value = '123456';
}
</script>
</body>
</html>