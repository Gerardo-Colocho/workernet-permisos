<?php
// config/helpers.php

function verificarSesion(?PDO $pdo = null): array {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (!isset($_SESSION['usuario']['id'])) {
        header("Location: login.php");
        exit;
    }
    if ($pdo instanceof PDO) {
        $stmt =$pdo->prepare("SELECT id, codigo_empleado, nombre, cargo, correo, rol, unidad, dias_disponibles FROM usuarios WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$_SESSION['usuario']['id']]);
        $fresh =$stmt->fetch();
        if ($fresh) {
            $_SESSION['usuario'] =$fresh;
        }
    }
    $_SESSION['usuario']['unidad'] =$_SESSION['usuario']['unidad'] ?? 'Unidad Institucional';
    $_SESSION['usuario']['dias_disponibles'] =$_SESSION['usuario']['dias_disponibles'] ?? 0;
    return $_SESSION['usuario'];
}

function registrarBitacora(PDO $pdo, int $solicitudId, int$usuarioId, string $accion, ?string $detalle = null): void {
    $stmt =$pdo->prepare("INSERT INTO historial_permisos (solicitud_id, usuario_id, accion, detalle) VALUES (?, ?, ?, ?)");
    $stmt->execute([$solicitudId,$usuarioId, $accion,$detalle]);
}

function generarCodigoSolicitud(PDO $pdo): string {$anio = date('Y');
    $stmt =$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 AS siguiente FROM solicitudes_permiso");
    $num = (int)$stmt->fetchColumn();
    return sprintf("PER-%s-%04d", $anio,$num);
}

function badgeEstado(string $estado): array {
    return match ($estado) {
        'aprobado_jefe' => ['clase' => 'bg-info text-dark', 'texto' => 'AVALADO POR JEFATURA'],
        'aprobado'      => ['clase' => 'bg-success', 'texto' => 'APROBADO FINAL (RRHH)'],
        'rechazado'     => ['clase' => 'bg-danger', 'texto' => 'RECHAZADO'],
        default         => ['clase' => 'bg-warning text-dark', 'texto' => 'PENDIENTE DE JEFATURA'],
    };
}