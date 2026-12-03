<?php
// index.php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/helpers.php';

$usuarioActual = verificarSesion($pdo);
$rolActual = $usuarioActual['rol'];
$mensaje = '';
$tipoAlerta = 'success';

// 0. Exportar reporte institucional a Excel nativo (.xlsx sin alertas)
if (isset($_GET['exportar']) && $_GET['exportar'] === 'excel') {
    require_once __DIR__ . '/config/excel_xlsx.php';

    $sqlExp = "SELECT s.codigo_solicitud, u.codigo_empleado, u.nombre AS solicitante, u.unidad,
                      t.nombre AS tipo_permiso, s.fecha_inicio, s.fecha_fin, s.horas_solicitadas,
                      s.estado, s.motivo, COALESCE(j.nombre, 'Pendiente') AS jefe,
                      COALESCE(r.nombre, 'Pendiente') AS rrhh, s.creado_en
               FROM solicitudes_permiso s
               INNER JOIN usuarios u ON s.usuario_id = u.id
               INNER JOIN tipos_permiso t ON s.tipo_permiso_id = t.id
               LEFT JOIN usuarios j ON s.jefe_id = j.id
               LEFT JOIN usuarios r ON s.rrhh_id = r.id";
    $paramsExp = [];
    if ($rolActual === 'empleado') {
        $sqlExp .= " WHERE s.usuario_id = ?";
        $paramsExp[] = $usuarioActual['id'];
    }
    $sqlExp .= " ORDER BY s.id DESC";
    $stmtExp = $pdo->prepare($sqlExp);
    $stmtExp->execute($paramsExp);
    $registros = $stmtExp->fetchAll();

    $filasExcel = [];
    foreach ($registros as $f) {
        $filasExcel[] = [
            $f['codigo_solicitud'],
            $f['codigo_empleado'],
            $f['solicitante'],
            $f['unidad'],
            $f['tipo_permiso'],
            date('d/m/Y H:i', strtotime($f['fecha_inicio'])),
            date('d/m/Y H:i', strtotime($f['fecha_fin'])),
            (float) $f['horas_solicitadas'],
            strtoupper($f['estado']),
            $f['motivo'],
            $f['jefe'],
            $f['rrhh'],
            date('d/m/Y H:i', strtotime($f['creado_en'])),
        ];
    }

    descargarExcelNativo(
        'Reporte_Permisos_CONACYT_' . date('Ymd_His') . '.xlsx',
        [
            'GOBIERNO DE EL SALVADOR · CONACYT — REPORTE DE PERMISOS Y LICENCIAS (WORKERNET)',
            'Generado el: ' . date('d/m/Y H:i') . ' · Usuario: ' . $usuarioActual['nombre']
        ],
        ['Código', 'Código Empleado', 'Solicitante', 'Unidad / Área', 'Tipo de Permiso', 'Inicio', 'Fin', 'Horas', 'Estado', 'Motivo', 'Jefatura', 'RRHH', 'Fecha Registro'],
        $filasExcel
    );
}

// 1. Crear nueva solicitud de permiso (con validación previa de saldo)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['crear_solicitud'])) {
    $tipoPermisoId = (int) ($_POST['tipo_permiso_id'] ?? 0);
    $fechaInicio   = trim($_POST['fecha_inicio'] ?? '');
    $fechaFin      = trim($_POST['fecha_fin'] ?? '');
    $motivo        = trim($_POST['motivo'] ?? '');
    $archivoNombre = null;

    $stmtTipo = $pdo->prepare("SELECT * FROM tipos_permiso WHERE id = ?");
    $stmtTipo->execute([$tipoPermisoId]);
    $tipoSeleccionado = $stmtTipo->fetch();

    if (!$tipoSeleccionado || empty($fechaInicio) || empty($fechaFin) || empty($motivo)) {
        $mensaje = "Completa todos los campos obligatorios.";
        $tipoAlerta = 'danger';
    } elseif (strtotime($fechaFin) <= strtotime($fechaInicio)) {
        $mensaje = "La fecha y hora de finalización debe ser posterior a la de inicio.";
        $tipoAlerta = 'danger';
    } else {
        $segundos = strtotime($fechaFin) - strtotime($fechaInicio);
        $horasSolicitadas = round($segundos / 3600, 2);
        $diasRequeridos = round($horasSolicitadas / 8, 2);

        if ($tipoSeleccionado['descuenta_saldo'] && $diasRequeridos > (float) $usuarioActual['dias_disponibles']) {
            $mensaje = "Saldo insuficiente: solicitas {$diasRequeridos} días ({$horasSolicitadas} hrs) y dispones de {$usuarioActual['dias_disponibles']} días.";
            $tipoAlerta = 'danger';
        } elseif ($tipoSeleccionado['requiere_comprobante'] && (empty($_FILES['comprobante']['name']) || $_FILES['comprobante']['error'] !== UPLOAD_ERR_OK)) {
            $mensaje = "El tipo de permiso '{$tipoSeleccionado['nombre']}' requiere adjuntar un comprobante oficial (PDF, JPG o PNG).";
            $tipoAlerta = 'warning';
        } else {
            if (!empty($_FILES['comprobante']['name']) && $_FILES['comprobante']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['comprobante']['name'], PATHINFO_EXTENSION));
                $permitidas = ['pdf', 'jpg', 'jpeg', 'png'];
                if (!in_array($ext, $permitidas, true)) {
                    $mensaje = "Formato de archivo no permitido. Solo se aceptan PDF, JPG o PNG.";
                    $tipoAlerta = 'danger';
                } else {
                    $archivoNombre = 'doc_' . time() . '_' . rand(1000, 9999) . '.' . $ext;
                    move_uploaded_file($_FILES['comprobante']['tmp_name'], __DIR__ . '/uploads/' . $archivoNombre);
                }
            }

            if ($tipoAlerta !== 'danger' && $tipoAlerta !== 'warning') {
                $codigoSolicitud = generarCodigoSolicitud($pdo);

                $sqlInsert = "INSERT INTO solicitudes_permiso
                              (codigo_solicitud, usuario_id, tipo_permiso_id, fecha_inicio, fecha_fin, horas_solicitadas, motivo, archivo_adjunto, estado)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pendiente')";
                $stmtInsert = $pdo->prepare($sqlInsert);
                $stmtInsert->execute([
                    $codigoSolicitud,
                    $usuarioActual['id'],
                    $tipoPermisoId,
                    $fechaInicio,
                    $fechaFin,
                    $horasSolicitadas,
                    $motivo,
                    $archivoNombre
                ]);

                $nuevaId = (int) $pdo->lastInsertId();
                registrarBitacora(
                    $pdo,
                    $nuevaId,
                    (int) $usuarioActual['id'],
                    'CREACION',
                    "Solicitud {$codigoSolicitud} registrada ({$horasSolicitadas} hrs / {$diasRequeridos} días) para '{$tipoSeleccionado['nombre']}'."
                );

                $mensaje = "Solicitud {$codigoSolicitud} registrada correctamente y enviada a revisión de jefatura.";
                $tipoAlerta = 'success';
            }
        }
    }
}

// 2. Cancelación por el empleado mientras esté pendiente
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancelar_solicitud'])) {
    $solicitudId = (int) ($_POST['solicitud_id'] ?? 0);
    $stmtOwn = $pdo->prepare("SELECT * FROM solicitudes_permiso WHERE id = ? AND usuario_id = ? AND estado = 'pendiente' LIMIT 1");
    $stmtOwn->execute([$solicitudId, $usuarioActual['id']]);
    $solPropia = $stmtOwn->fetch();

    if ($solPropia) {
        $stmtCancel = $pdo->prepare("UPDATE solicitudes_permiso SET estado = 'rechazado', comentario_jefe = 'Cancelada por el colaborador antes de revisión.' WHERE id = ?");
        $stmtCancel->execute([$solicitudId]);
        registrarBitacora($pdo, $solicitudId, (int) $usuarioActual['id'], 'CANCELACION_USUARIO', "Solicitud {$solPropia['codigo_solicitud']} cancelada por el solicitante.");
        $mensaje = "Solicitud {$solPropia['codigo_solicitud']} cancelada correctamente.";
        $tipoAlerta = 'info';
    }
}

// 3. Revisión institucional: Jefatura avala/rechaza; RRHH aprueba final/rechaza
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['procesar_revision'])) {
    $solicitudId = (int) ($_POST['solicitud_id'] ?? 0);
    $decision    = $_POST['decision'] ?? '';
    $comentario  = trim($_POST['comentario'] ?? '');

    $sqlSol = "SELECT s.*, t.descuenta_saldo, t.nombre AS tipo_nombre, u.dias_disponibles
               FROM solicitudes_permiso s
               INNER JOIN tipos_permiso t ON s.tipo_permiso_id = t.id
               INNER JOIN usuarios u ON s.usuario_id = u.id
               WHERE s.id = ? LIMIT 1";
    $stmtSol = $pdo->prepare($sqlSol);
    $stmtSol->execute([$solicitudId]);
    $sol = $stmtSol->fetch();

    if (!$sol) {
        $mensaje = "Solicitud no encontrada.";
        $tipoAlerta = 'danger';
    } elseif (!in_array($decision, ['aprobar', 'rechazar'], true)) {
        $mensaje = "Acción no válida.";
        $tipoAlerta = 'danger';
    } elseif ($decision === 'rechazar' && empty($comentario)) {
        $mensaje = "Es obligatorio indicar una observación o motivo al rechazar una solicitud.";
        $tipoAlerta = 'warning';
    } else {
        if ($rolActual === 'jefe' && $sol['estado'] === 'pendiente') {
            if ($decision === 'aprobar') {
                $stmtUpd = $pdo->prepare("UPDATE solicitudes_permiso
                                          SET estado = 'aprobado_jefe', jefe_id = ?, fecha_revision_jefe = NOW(), comentario_jefe = ?
                                          WHERE id = ?");
                $stmtUpd->execute([$usuarioActual['id'], $comentario ?: 'Avalado por jefatura de unidad.', $solicitudId]);
                registrarBitacora($pdo, $solicitudId, (int) $usuarioActual['id'], 'AVAL_JEFATURA', $comentario ?: 'Avalado por jefatura.');
                $mensaje = "Solicitud {$sol['codigo_solicitud']} avalada. Pasó a Desarrollo Humano (RRHH).";
            } else {
                $stmtUpd = $pdo->prepare("UPDATE solicitudes_permiso
                                          SET estado = 'rechazado', jefe_id = ?, fecha_revision_jefe = NOW(), comentario_jefe = ?
                                          WHERE id = ?");
                $stmtUpd->execute([$usuarioActual['id'], $comentario, $solicitudId]);
                registrarBitacora($pdo, $solicitudId, (int) $usuarioActual['id'], 'RECHAZO_JEFATURA', $comentario);
                $mensaje = "Solicitud {$sol['codigo_solicitud']} rechazada por jefatura.";
            }
        } elseif ($rolActual === 'rrhh' && in_array($sol['estado'], ['pendiente', 'aprobado_jefe'], true)) {
            if ($decision === 'aprobar') {
                $pdo->beginTransaction();
                try {
                    $stmtUpd = $pdo->prepare("UPDATE solicitudes_permiso
                                              SET estado = 'aprobado', rrhh_id = ?, fecha_revision_rrhh = NOW(), comentario_rrhh = ?
                                              WHERE id = ?");
                    $stmtUpd->execute([$usuarioActual['id'], $comentario ?: 'Aprobado por Desarrollo Humano.', $solicitudId]);

                    if ($sol['descuenta_saldo']) {
                        $diasADescontar = round((float) $sol['horas_solicitadas'] / 8, 2);
                        $stmtDesc = $pdo->prepare("UPDATE usuarios
                                                   SET dias_disponibles = GREATEST(0, dias_disponibles - ?)
                                                   WHERE id = ?");
                        $stmtDesc->execute([$diasADescontar, $sol['usuario_id']]);
                    }

                    registrarBitacora($pdo, $solicitudId, (int) $usuarioActual['id'], 'APROBACION_RRHH', $comentario ?: 'Aprobación definitiva por Desarrollo Humano.');
                    $pdo->commit();
                    $mensaje = "Solicitud {$sol['codigo_solicitud']} aprobada oficialmente por Desarrollo Humano.";
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    $mensaje = "Error al aprobar la solicitud: " . $e->getMessage();
                    $tipoAlerta = 'danger';
                }
            } else {
                $stmtUpd = $pdo->prepare("UPDATE solicitudes_permiso
                                          SET estado = 'rechazado', rrhh_id = ?, fecha_revision_rrhh = NOW(), comentario_rrhh = ?
                                          WHERE id = ?");
                $stmtUpd->execute([$usuarioActual['id'], $comentario, $solicitudId]);
                registrarBitacora($pdo, $solicitudId, (int) $usuarioActual['id'], 'RECHAZO_RRHH', $comentario);
                $mensaje = "Solicitud {$sol['codigo_solicitud']} rechazada por Desarrollo Humano.";
            }
        } else {
            $mensaje = "No tienes permisos o la solicitud ya no está disponible para tu etapa de revisión.";
            $tipoAlerta = 'warning';
        }
    }
}

$usuarioActual = verificarSesion($pdo);

$filtroEstado = $_GET['estado'] ?? 'todos';
$estadosValidos = ['pendiente', 'aprobado_jefe', 'aprobado', 'rechazado'];

$tiposPermiso = $pdo->query("SELECT * FROM tipos_permiso ORDER BY id ASC")->fetchAll();

if ($rolActual === 'empleado') {
    $stmtStats = $pdo->prepare("SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN estado = 'pendiente' THEN 1 ELSE 0 END) AS pendiente,
        SUM(CASE WHEN estado = 'aprobado_jefe' THEN 1 ELSE 0 END) AS aprobado_jefe,
        SUM(CASE WHEN estado = 'aprobado' THEN 1 ELSE 0 END) AS aprobado,
        SUM(CASE WHEN estado = 'rechazado' THEN 1 ELSE 0 END) AS rechazado
        FROM solicitudes_permiso WHERE usuario_id = ?");
    $stmtStats->execute([$usuarioActual['id']]);
    $conteos = $stmtStats->fetch();
} else {
    $conteos = $pdo->query("SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN estado = 'pendiente' THEN 1 ELSE 0 END) AS pendiente,
        SUM(CASE WHEN estado = 'aprobado_jefe' THEN 1 ELSE 0 END) AS aprobado_jefe,
        SUM(CASE WHEN estado = 'aprobado' THEN 1 ELSE 0 END) AS aprobado,
        SUM(CASE WHEN estado = 'rechazado' THEN 1 ELSE 0 END) AS rechazado
        FROM solicitudes_permiso")->fetch();
}

$sqlListado = "SELECT s.*,
                      u.nombre AS solicitante,
                      u.codigo_empleado,
                      u.cargo,
                      u.unidad,
                      t.nombre AS tipo_permiso,
                      t.descuenta_saldo,
                      j.nombre AS nombre_jefe,
                      r.nombre AS nombre_rrhh
               FROM solicitudes_permiso s
               INNER JOIN usuarios u ON s.usuario_id = u.id
               INNER JOIN tipos_permiso t ON s.tipo_permiso_id = t.id
               LEFT JOIN usuarios j ON s.jefe_id = j.id
               LEFT JOIN usuarios r ON s.rrhh_id = r.id";

$params = [];
if ($rolActual === 'empleado') {
    $sqlListado .= " WHERE s.usuario_id = ?";
    $params[] = $usuarioActual['id'];
    if (in_array($filtroEstado, $estadosValidos, true)) {
        $sqlListado .= " AND s.estado = ?";
        $params[] = $filtroEstado;
    }
} elseif (in_array($filtroEstado, $estadosValidos, true)) {
    $sqlListado .= " WHERE s.estado = ?";
    $params[] = $filtroEstado;
}

$sqlListado .= " ORDER BY s.id DESC";
$stmtListado = $pdo->prepare($sqlListado);
$stmtListado->execute($params);
$solicitudes = $stmtListado->fetchAll();

if ($rolActual === 'empleado') {
    $stmtBit = $pdo->prepare("SELECT h.*, u.nombre AS actor, s.codigo_solicitud
                              FROM historial_permisos h
                              INNER JOIN usuarios u ON h.usuario_id = u.id
                              INNER JOIN solicitudes_permiso s ON h.solicitud_id = s.id
                              WHERE s.usuario_id = ?
                              ORDER BY h.id DESC LIMIT 10");
    $stmtBit->execute([$usuarioActual['id']]);
    $bitacora = $stmtBit->fetchAll();
} else {
    $bitacora = $pdo->query("SELECT h.*, u.nombre AS actor, s.codigo_solicitud
                              FROM historial_permisos h
                              INNER JOIN usuarios u ON h.usuario_id = u.id
                              INNER JOIN solicitudes_permiso s ON h.solicitud_id = s.id
                              ORDER BY h.id DESC LIMIT 10")->fetchAll();
}

// Datos exclusivos para el panel de RRHH: control de saldos de colaboradores
$saldosPersonal = [];
if ($rolActual === 'rrhh') {
    $saldosPersonal = $pdo->query("SELECT codigo_empleado, nombre, cargo, unidad, rol, dias_disponibles FROM usuarios ORDER BY nombre ASC")->fetchAll();
}

// Configuración visual por rol
$tituloModulo = match ($rolActual) {
    'jefe' => 'Panel de Supervisión y Aval de Jefatura',
    'rrhh' => 'Centro de Control · Desarrollo Humano (RRHH)',
    default => 'Portal del Colaborador · Solicitud de Permisos',
};

$rolEtiqueta = match ($rolActual) {
    'jefe' => 'Jefatura de Unidad',
    'rrhh' => 'Desarrollo Humano (RRHH)',
    default => 'Colaborador Institucional',
};

$badgeRolColor = match ($rolActual) {
    'jefe' => 'bg-warning text-dark',
    'rrhh' => 'bg-success text-white',
    default => 'bg-primary text-white',
};
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WORKERNET · CONACYT | <?= htmlspecialchars($tituloModulo) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        :root {
            --goes-navy: #0b1f3a;
            --goes-blue: #163a6b;
            --goes-accent: #1d63b8;
            --surface-bg: #eef2f7;
            --border-subtle: #dce4ee;
        }
        body {
            background-color: var(--surface-bg);
            font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            color: #1e293b;
            font-size: 0.92rem;
        }
        .goes-ribbon {
            background-color: #061325;
            color: #cbd5e1;
            font-size: 0.75rem;
            letter-spacing: 0.03em;
            border-bottom: 1px solid rgba(255,255,255,0.08);
        }
        .app-shell {
            display: flex;
            min-height: calc(100vh - 29px);
        }
        .sidebar {
            width: 265px;
            background: linear-gradient(180deg, var(--goes-navy) 0%, #0f294d 100%);
            color: #fff;
            flex-shrink: 0;
            display: flex;
            flex-direction: column;
            border-right: 1px solid rgba(255,255,255,0.08);
        }
        .brand-box {
            padding: 1.35rem 1.25rem;
            border-bottom: 1px solid rgba(255,255,255,0.1);
        }
        .brand-emblem {
            width: 42px;
            height: 42px;
            border-radius: 10px;
            background: rgba(29, 99, 184, 0.28);
            border: 1px solid rgba(96, 165, 250, 0.45);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            color: #7dd3fc;
        }
        .nav-section-title {
            font-size: 0.68rem;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: #94a3b8;
            padding: 1rem 1.25rem 0.4rem;
            font-weight: 700;
        }
        .sidebar-link {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0.65rem 1.25rem;
            color: #cbd5e1;
            text-decoration: none;
            font-weight: 500;
            border-left: 3px solid transparent;
            transition: all 0.15s ease;
        }
        .sidebar-link:hover {
            background: rgba(255,255,255,0.06);
            color: #fff;
        }
        .sidebar-link.active {
            background: rgba(29, 99, 184, 0.25);
            color: #fff;
            border-left-color: #38bdf8;
            font-weight: 600;
        }
        .main-area {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
        }
        .topbar-institucional {
            background: #fff;
            border-bottom: 1px solid var(--border-subtle);
            padding: 0.85rem 1.75rem;
        }
        .saldo-pill {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            border-radius: 10px;
            padding: 0.45rem 0.9rem;
            font-weight: 700;
        }
        .kpi-card {
            background: #fff;
            border: 1px solid var(--border-subtle);
            border-radius: 12px;
            padding: 1rem 1.15rem;
            box-shadow: 0 2px 6px rgba(11, 31, 58, 0.03);
            transition: transform 0.15s ease, border-color 0.15s ease;
            text-decoration: none;
            color: inherit;
            display: block;
        }
        .kpi-card:hover {
            transform: translateY(-2px);
            border-color: #93c5fd;
        }
        .kpi-card.selected {
            border: 2px solid var(--goes-accent);
            background: #f8fbff;
        }
        .inst-card {
            background: #fff;
            border: 1px solid var(--border-subtle);
            border-radius: 12px;
            box-shadow: 0 3px 12px rgba(11, 31, 58, 0.04);
            overflow: hidden;
        }
        .inst-card-header {
            background: #f8fafc;
            border-bottom: 1px solid var(--border-subtle);
            padding: 0.9rem 1.2rem;
        }
        .table thead th {
            background-color: #f8fafc;
            color: #475569;
            font-size: 0.74rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            font-weight: 700;
            border-bottom: 1px solid var(--border-subtle);
        }
        .timeline-item {
            position: relative;
            padding-left: 1.5rem;
            padding-bottom: 1rem;
            border-left: 2px solid #cbd5e1;
        }
        .timeline-item:last-child {
            border-left-color: transparent;
            padding-bottom: 0;
        }
        .timeline-dot {
            position: absolute;
            left: -6px;
            top: 3px;
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: var(--goes-accent);
        }
        .stepper-box {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 0.85rem 1rem;
        }
        .step-pill {
            display: flex;
            align-items: center;
            gap: 0.45rem;
            font-weight: 600;
            font-size: 0.78rem;
        }
        .step-dot {
            width: 24px;
            height: 24px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 0.75rem;
        }
        @media (max-width: 991.98px) {
            .sidebar { display: none; }
        }
    </style>
</head>
<body>

<div class="goes-ribbon py-1 px-4 d-flex justify-content-between align-items-center">
    <div>
        <i class="bi bi-building-check me-1 text-info"></i>
        <strong>GOBIERNO DE EL SALVADOR</strong> · Consejo Nacional de Ciencia y Tecnología (CONACYT)
    </div>
    <div class="d-none d-sm-block">
        Plataforma Interna <strong>WORKERNET v2.6</strong>
    </div>
</div>

<div class="app-shell">
    <aside class="sidebar">
        <div class="brand-box d-flex align-items-center gap-3">
            <div class="brand-emblem">
                <i class="bi bi-shield-lock-fill"></i>
            </div>
            <div>
                <div class="fw-bold tracking-tight" style="font-size: 1.05rem;">WORKERNET</div>
                <div class="text-white-50" style="font-size: 0.72rem;">Talento Humano · CONACYT</div>
            </div>
        </div>

        <div class="nav-section-title">
            <?= $rolActual === 'empleado' ? 'Mis Permisos' : 'Bandeja Institucional' ?>
        </div>
        <a href="index.php?estado=todos" class="sidebar-link <?= $filtroEstado === 'todos' ? 'active' : '' ?>">
            <span><i class="bi bi-grid-1x2 me-2"></i> <?= $rolActual === 'empleado' ? 'Mis Solicitudes' : 'Todas las Solicitudes' ?></span>
            <span class="badge bg-secondary bg-opacity-50"><?= (int)($conteos['total'] ?? 0) ?></span>
        </a>
        <a href="index.php?estado=pendiente" class="sidebar-link <?= $filtroEstado === 'pendiente' ? 'active' : '' ?>">
            <span><i class="bi bi-hourglass-split me-2 text-warning"></i> Pendientes Jefe</span>
            <span class="badge bg-warning text-dark"><?= (int)($conteos['pendiente'] ?? 0) ?></span>
        </a>
        <a href="index.php?estado=aprobado_jefe" class="sidebar-link <?= $filtroEstado === 'aprobado_jefe' ? 'active' : '' ?>">
            <span><i class="bi bi-person-check me-2 text-info"></i> En Revisión RRHH</span>
            <span class="badge bg-info text-dark"><?= (int)($conteos['aprobado_jefe'] ?? 0) ?></span>
        </a>
        <a href="index.php?estado=aprobado" class="sidebar-link <?= $filtroEstado === 'aprobado' ? 'active' : '' ?>">
            <span><i class="bi bi-check-circle me-2 text-success"></i> Aprobados Final</span>
            <span class="badge bg-success"><?= (int)($conteos['aprobado'] ?? 0) ?></span>
        </a>
        <a href="index.php?estado=rechazado" class="sidebar-link <?= $filtroEstado === 'rechazado' ? 'active' : '' ?>">
            <span><i class="bi bi-x-circle me-2 text-danger"></i> Rechazados</span>
            <span class="badge bg-danger"><?= (int)($conteos['rechazado'] ?? 0) ?></span>
        </a>

        <div class="nav-section-title">Reportes y Control</div>
        <a href="index.php?exportar=excel" class="sidebar-link">
            <span><i class="bi bi-file-earmark-spreadsheet me-2 text-success"></i> Exportar Excel (.xlsx)</span>
        </a>
        <?php if ($rolActual === 'rrhh'): ?>
            <a href="#seccion-saldos" class="sidebar-link">
                <span><i class="bi bi-people me-2 text-info"></i> Saldos del Personal</span>
            </a>
        <?php endif; ?>
        <a href="#seccion-bitacora" class="sidebar-link">
            <span><i class="bi bi-journal-text me-2"></i> Bitácora Auditoría</span>
        </a>

        <div class="mt-auto p-3 border-top border-white border-opacity-10">
            <div class="small text-white-50 mb-1">Sesión activa:</div>
            <div class="fw-semibold small text-truncate"><?= htmlspecialchars($usuarioActual['nombre']) ?></div>
            <div class="text-info" style="font-size: 0.72rem;"><?= htmlspecialchars($usuarioActual['codigo_empleado']) ?> · <?= htmlspecialchars($rolEtiqueta) ?></div>
            <a href="logout.php" class="btn btn-sm btn-outline-light w-100 mt-3">
                <i class="bi bi-box-arrow-right me-1"></i> Cerrar Sesión
            </a>
        </div>
    </aside>

    <div class="main-area">
        <header class="topbar-institucional d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <div class="d-flex align-items-center gap-2">
                    <h5 class="fw-bold mb-0" style="color: var(--goes-navy);"><?= htmlspecialchars($tituloModulo) ?></h5>
                    <span class="badge <?= $badgeRolColor ?>"><?= htmlspecialchars($rolEtiqueta) ?></span>
                </div>
                <div class="text-muted small">
                    <?= htmlspecialchars($usuarioActual['unidad']) ?> · <?= htmlspecialchars($usuarioActual['cargo']) ?>
                </div>
            </div>

            <div class="d-flex align-items-center gap-3">
                <?php if (in_array($rolActual, ['jefe', 'rrhh'], true)): ?>
                    <button type="button" class="btn btn-primary btn-sm fw-semibold px-3" style="background-color: var(--goes-blue); border-color: var(--goes-blue);" data-bs-toggle="modal" data-bs-target="#modalNuevaSolicitudRole">
                        <i class="bi bi-plus-lg me-1"></i> Solicitar mi Permiso
                    </button>
                <?php endif; ?>

                <div class="saldo-pill d-flex align-items-center gap-2">
                    <i class="bi bi-calendar2-check fs-5"></i>
                    <div>
                        <div style="font-size: 0.68rem; text-transform: uppercase; letter-spacing: 0.04em;" class="text-primary">Mi Saldo</div>
                        <div style="line-height: 1.1;"><?= number_format((float)$usuarioActual['dias_disponibles'], 2) ?> días</div>
                    </div>
                </div>
                <a href="logout.php" class="btn btn-outline-danger btn-sm d-lg-none">
                    <i class="bi bi-box-arrow-right"></i>
                </a>
            </div>
        </header>

        <div class="p-4">
            <?php if ($mensaje): ?>
                <div class="alert alert-<?= $tipoAlerta ?> alert-dismissible fade show shadow-sm border-0" role="alert">
                    <i class="bi bi-info-circle-fill me-1"></i> <?= htmlspecialchars($mensaje) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- KPIs por Rol -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-xl-3">
                    <a href="index.php?estado=pendiente" class="kpi-card border-start border-warning border-4 <?= $filtroEstado === 'pendiente' ? 'selected' : '' ?>">
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="text-muted small fw-bold">
                                <?= $rolActual === 'jefe' ? 'POR AVALAR (TU BANDEJA)' : 'PENDIENTES JEFATURA' ?>
                            </span>
                            <span class="badge bg-warning bg-opacity-25 text-dark"><i class="bi bi-hourglass-split"></i></span>
                        </div>
                        <div class="fs-3 fw-bold mt-1"><?= (int)($conteos['pendiente'] ?? 0) ?></div>
                        <div class="text-muted" style="font-size: 0.74rem;">En espera de aval técnico</div>
                    </a>
                </div>
                <div class="col-6 col-xl-3">
                    <a href="index.php?estado=aprobado_jefe" class="kpi-card border-start border-info border-4 <?= $filtroEstado === 'aprobado_jefe' ? 'selected' : '' ?>">
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="text-muted small fw-bold">
                                <?= $rolActual === 'rrhh' ? 'POR APROBAR (TU BANDEJA)' : 'AVALADOS (EN RRHH)' ?>
                            </span>
                            <span class="badge bg-info bg-opacity-25 text-dark"><i class="bi bi-person-check"></i></span>
                        </div>
                        <div class="fs-3 fw-bold mt-1"><?= (int)($conteos['aprobado_jefe'] ?? 0) ?></div>
                        <div class="text-muted" style="font-size: 0.74rem;">Pendientes de visto bueno RRHH</div>
                    </a>
                </div>
                <div class="col-6 col-xl-3">
                    <a href="index.php?estado=aprobado" class="kpi-card border-start border-success border-4 <?= $filtroEstado === 'aprobado' ? 'selected' : '' ?>">
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="text-muted small fw-bold">APROBADOS FINAL</span>
                            <span class="badge bg-success bg-opacity-25 text-success"><i class="bi bi-check-circle"></i></span>
                        </div>
                        <div class="fs-3 fw-bold text-success mt-1"><?= (int)($conteos['aprobado'] ?? 0) ?></div>
                        <div class="text-muted" style="font-size: 0.74rem;">Con boleta oficial habilitada</div>
                    </a>
                </div>
                <div class="col-6 col-xl-3">
                    <a href="index.php?estado=rechazado" class="kpi-card border-start border-danger border-4 <?= $filtroEstado === 'rechazado' ? 'selected' : '' ?>">
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="text-muted small fw-bold">RECHAZADOS / ANULADOS</span>
                            <span class="badge bg-danger bg-opacity-25 text-danger"><i class="bi bi-x-circle"></i></span>
                        </div>
                        <div class="fs-3 fw-bold text-danger mt-1"><?= (int)($conteos['rechazado'] ?? 0) ?></div>
                        <div class="text-muted" style="font-size: 0.74rem;">Con observación registrada</div>
                    </a>
                </div>
            </div>

            <div class="row g-4">
                <?php if ($rolActual === 'empleado'): ?>
                    <!-- VISTA EMPLEADO: Formulario fijo a la izquierda + Bandeja a la derecha -->
                    <div class="col-xl-4">
                        <div class="inst-card">
                            <div class="inst-card-header d-flex align-items-center justify-content-between">
                                <h6 class="mb-0 fw-bold" style="color: var(--goes-navy);">
                                    <i class="bi bi-file-earmark-plus text-primary me-1"></i> Nueva Solicitud de Permiso
                                </h6>
                                <span class="badge bg-light text-secondary border">Formulario Oficial</span>
                            </div>
                            <div class="p-3">
                                <form method="POST" enctype="multipart/form-data">
                                    <div class="mb-3">
                                        <label class="form-label small fw-semibold">Tipo de Permiso / Licencia</label>
                                        <select name="tipo_permiso_id" class="form-select form-select-sm select-tipo-permiso" required>
                                            <option value="">Seleccione una categoría...</option>
                                            <?php foreach ($tiposPermiso as $tp): ?>
                                                <option value="<?= $tp['id'] ?>"
                                                        data-comprobante="<?= $tp['requiere_comprobante'] ? '1' : '0' ?>"
                                                        data-saldo="<?= $tp['descuenta_saldo'] ? '1' : '0' ?>">
                                                    <?= htmlspecialchars($tp['nombre']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="form-text text-primary fw-medium ayuda-tipo-permiso"></div>
                                    </div>

                                    <div class="row g-2 mb-3">
                                        <div class="col-sm-6">
                                            <label class="form-label small fw-semibold">Inicio de Ausencia</label>
                                            <input type="datetime-local" name="fecha_inicio" class="form-control form-control-sm input-fecha-inicio" required>
                                        </div>
                                        <div class="col-sm-6">
                                            <label class="form-label small fw-semibold">Retorno a Labores</label>
                                            <input type="datetime-local" name="fecha_fin" class="form-control form-control-sm input-fecha-fin" required>
                                        </div>
                                    </div>

                                    <div class="alert alert-light border py-2 px-3 mb-3 small d-flex justify-content-between align-items-center">
                                        <span class="text-muted">Cálculo automático:</span>
                                        <strong class="text-dark label-horas-estimadas">0.00 hrs (0.00 días)</strong>
                                    </div>

                                    <div class="mb-3">
                                        <label class="form-label small fw-semibold">Justificación Institucional / Motivo</label>
                                        <textarea name="motivo" rows="3" class="form-control form-control-sm" required
                                                  placeholder="Describa el motivo del permiso o licencia..."></textarea>
                                    </div>

                                    <div class="mb-3">
                                        <label class="form-label small fw-semibold">Documento de Respaldo (PDF, JPG, PNG)</label>
                                        <input type="file" name="comprobante" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png">
                                    </div>

                                    <button type="submit" name="crear_solicitud" class="btn btn-primary w-100 fw-semibold py-2" style="background-color: var(--goes-blue); border-color: var(--goes-blue);">
                                        <i class="bi bi-send-check me-1"></i> Enviar a Revisión
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Columna Principal: Ocupa 8 cols en Empleado y 12 cols (ancho completo) en Jefe / RRHH -->
                <div class="<?= $rolActual === 'empleado' ? 'col-xl-8' : 'col-12' ?>">
                    <div class="inst-card mb-4">
                        <div class="inst-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div class="d-flex align-items-center gap-2">
                                <h6 class="mb-0 fw-bold" style="color: var(--goes-navy);">
                                    <i class="bi bi-inboxes text-primary me-1"></i>
                                    <?= match ($rolActual) {
                                        'jefe' => 'Bandeja de Revisión de Jefatura (Personal de la Institución)',
                                        'rrhh' => 'Bandeja Central de Aprobación · Desarrollo Humano',
                                        default => 'Mis Solicitudes Registradas',
                                    } ?>
                                </h6>
                                <?php if ($filtroEstado !== 'todos'): ?>
                                    <a href="index.php?estado=todos" class="badge bg-dark text-decoration-none">
                                        Filtro: <?= strtoupper(htmlspecialchars($filtroEstado)) ?> ×
                                    </a>
                                <?php endif; ?>
                            </div>

                            <div class="input-group input-group-sm" style="max-width: 300px;">
                                <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
                                <input type="text" id="buscadorTabla" class="form-control" placeholder="Buscar código, nombre o motivo...">
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0" id="tablaSolicitudes">
                                <thead>
                                    <tr>
                                        <th>Expediente</th>
                                        <th>Colaborador</th>
                                        <th>Permiso y Duración</th>
                                        <th>Estado</th>
                                        <th>Documentos</th>
                                        <th><?= $rolActual === 'empleado' ? 'Opciones' : 'Dictamen / Firma' ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($solicitudes)): ?>
                                        <tr>
                                            <td colspan="6" class="text-center text-muted py-5">
                                                <i class="bi bi-folder2-open fs-3 d-block mb-1"></i>
                                                No hay solicitudes registradas en esta vista.
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($solicitudes as $s): ?>
                                            <?php
                                                $badge = badgeEstado($s['estado']);
                                                $puedeActuarAqui =
                                                    ($rolActual === 'jefe' && $s['estado'] === 'pendiente') ||
                                                    ($rolActual === 'rrhh' && in_array($s['estado'], ['pendiente', 'aprobado_jefe'], true));
                                                $esPropiaPendiente = ($rolActual === 'empleado' && (int)$s['usuario_id'] === (int)$usuarioActual['id'] && $s['estado'] === 'pendiente');
                                                $diasCalc = round((float)$s['horas_solicitadas'] / 8, 2);
                                                $impactoSaldo = $s['descuenta_saldo'] ? "-{$diasCalc} días de saldo" : "Sin descuento de saldo";
                                                $fechaJefeFmt = $s['fecha_revision_jefe'] ? date('d/m/Y H:i', strtotime($s['fecha_revision_jefe'])) : 'En espera';
                                                $fechaRrhhFmt = $s['fecha_revision_rrhh'] ? date('d/m/Y H:i', strtotime($s['fecha_revision_rrhh'])) : 'En espera';
                                            ?>
                                            <tr>
                                                <td class="text-nowrap">
                                                    <button type="button"
                                                            class="btn btn-link p-0 fw-bold text-decoration-none"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#modalDetalleSolicitud"
                                                            data-id="<?= $s['id'] ?>"
                                                            data-codigo="<?= htmlspecialchars($s['codigo_solicitud']) ?>"
                                                            data-codemp="<?= htmlspecialchars($s['codigo_empleado']) ?>"
                                                            data-solicitante="<?= htmlspecialchars($s['solicitante']) ?>"
                                                            data-cargo="<?= htmlspecialchars($s['cargo']) ?>"
                                                            data-unidad="<?= htmlspecialchars($s['unidad']) ?>"
                                                            data-tipo="<?= htmlspecialchars($s['tipo_permiso']) ?>"
                                                            data-inicio="<?= date('d/m/Y H:i', strtotime($s['fecha_inicio'])) ?>"
                                                            data-fin="<?= date('d/m/Y H:i', strtotime($s['fecha_fin'])) ?>"
                                                            data-horas="<?= number_format((float)$s['horas_solicitadas'], 2) ?>"
                                                            data-impacto="<?= htmlspecialchars($impactoSaldo) ?>"
                                                            data-motivo="<?= htmlspecialchars($s['motivo']) ?>"
                                                            data-rawestado="<?= htmlspecialchars($s['estado']) ?>"
                                                            data-estado="<?= htmlspecialchars($badge['texto']) ?>"
                                                            data-jefe="<?= htmlspecialchars($s['nombre_jefe'] ?? 'Pendiente de aval') ?>"
                                                            data-fechajefe="<?= htmlspecialchars($fechaJefeFmt) ?>"
                                                            data-comjefe="<?= htmlspecialchars($s['comentario_jefe'] ?? 'Sin observaciones registradas') ?>"
                                                            data-rrhh="<?= htmlspecialchars($s['nombre_rrhh'] ?? 'Pendiente de visto bueno') ?>"
                                                            data-fecharrhh="<?= htmlspecialchars($fechaRrhhFmt) ?>"
                                                            data-comrrhh="<?= htmlspecialchars($s['comentario_rrhh'] ?? 'Sin observaciones registradas') ?>"
                                                            data-adjunto="<?= htmlspecialchars($s['archivo_adjunto'] ?? '') ?>">
                                                        <?= htmlspecialchars($s['codigo_solicitud']) ?>
                                                    </button><br>
                                                    <small class="text-muted"><?= date('d/m/Y', strtotime($s['creado_en'])) ?></small>
                                                </td>
                                                <td>
                                                    <div class="fw-semibold"><?= htmlspecialchars($s['solicitante']) ?></div>
                                                    <small class="text-muted d-block"><?= htmlspecialchars($s['unidad']) ?></small>
                                                    <small class="text-secondary d-block mt-1"><strong>Motivo:</strong> <?= htmlspecialchars($s['motivo']) ?></small>
                                                </td>
                                                <td class="text-nowrap">
                                                    <div class="fw-semibold"><?= htmlspecialchars($s['tipo_permiso']) ?></div>
                                                    <small class="text-muted d-block">
                                                        <?= date('d/m/Y H:i', strtotime($s['fecha_inicio'])) ?> → <?= date('d/m/Y H:i', strtotime($s['fecha_fin'])) ?>
                                                    </small>
                                                    <span class="badge bg-light text-dark border mt-1"><?= number_format((float)$s['horas_solicitadas'], 2) ?> hrs</span>
                                                </td>
                                                <td>
                                                    <span class="badge <?= $badge['clase'] ?>"><?= htmlspecialchars($badge['texto']) ?></span>
                                                    <?php if ($s['nombre_jefe']): ?>
                                                        <div class="small text-muted mt-1">Jefe: <?= htmlspecialchars($s['nombre_jefe']) ?></div>
                                                    <?php endif; ?>
                                                    <?php if ($s['nombre_rrhh']): ?>
                                                        <div class="small text-success">RRHH: <?= htmlspecialchars($s['nombre_rrhh']) ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-nowrap">
                                                    <?php if ($s['archivo_adjunto']): ?>
                                                        <a href="uploads/<?= urlencode($s['archivo_adjunto']) ?>" target="_blank" class="btn btn-sm btn-outline-secondary mb-1">
                                                            <i class="bi bi-paperclip"></i> Adjunto
                                                        </a><br>
                                                    <?php endif; ?>
                                                    <?php if ($s['estado'] === 'aprobado'): ?>
                                                        <a href="boleta.php?id=<?= $s['id'] ?>" target="_blank" class="btn btn-sm btn-success">
                                                            <i class="bi bi-printer"></i> Boleta
                                                        </a>
                                                    <?php elseif (!$s['archivo_adjunto']): ?>
                                                        <span class="text-muted small">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="min-width: 220px;">
                                                    <?php if ($puedeActuarAqui): ?>
                                                        <form method="POST" class="d-grid gap-1">
                                                            <input type="hidden" name="solicitud_id" value="<?= $s['id'] ?>">
                                                            <input type="text" name="comentario" class="form-control form-control-sm"
                                                                   placeholder="Observación o dictamen...">
                                                            <div class="d-flex gap-1">
                                                                <button type="submit" name="procesar_revision" value="1"
                                                                        onclick="this.form.decision.value='aprobar'"
                                                                        class="btn btn-sm btn-success w-50 fw-semibold">
                                                                    <?= $rolActual === 'jefe' ? 'Avalar' : 'Aprobar' ?>
                                                                </button>
                                                                <button type="submit" name="procesar_revision" value="1"
                                                                        onclick="this.form.decision.value='rechazar'"
                                                                        class="btn btn-sm btn-danger w-50 fw-semibold">
                                                                    Rechazar
                                                                </button>
                                                            </div>
                                                            <input type="hidden" name="decision" value="">
                                                        </form>
                                                    <?php elseif ($esPropiaPendiente): ?>
                                                        <form method="POST" onsubmit="return confirm('¿Deseas cancelar esta solicitud pendiente?');">
                                                            <input type="hidden" name="solicitud_id" value="<?= $s['id'] ?>">
                                                            <button type="submit" name="cancelar_solicitud" class="btn btn-sm btn-outline-danger">
                                                                <i class="bi bi-x-lg"></i> Cancelar
                                                            </button>
                                                        </form>
                                                    <?php else: ?>
                                                        <button type="button"
                                                                class="btn btn-sm btn-outline-primary"
                                                                data-bs-toggle="modal"
                                                                data-bs-target="#modalDetalleSolicitud"
                                                                data-id="<?= $s['id'] ?>"
                                                                data-codigo="<?= htmlspecialchars($s['codigo_solicitud']) ?>"
                                                                data-codemp="<?= htmlspecialchars($s['codigo_empleado']) ?>"
                                                                data-solicitante="<?= htmlspecialchars($s['solicitante']) ?>"
                                                                data-cargo="<?= htmlspecialchars($s['cargo']) ?>"
                                                                data-unidad="<?= htmlspecialchars($s['unidad']) ?>"
                                                                data-tipo="<?= htmlspecialchars($s['tipo_permiso']) ?>"
                                                                data-inicio="<?= date('d/m/Y H:i', strtotime($s['fecha_inicio'])) ?>"
                                                                data-fin="<?= date('d/m/Y H:i', strtotime($s['fecha_fin'])) ?>"
                                                                data-horas="<?= number_format((float)$s['horas_solicitadas'], 2) ?>"
                                                                data-impacto="<?= htmlspecialchars($impactoSaldo) ?>"
                                                                data-motivo="<?= htmlspecialchars($s['motivo']) ?>"
                                                                data-rawestado="<?= htmlspecialchars($s['estado']) ?>"
                                                                data-estado="<?= htmlspecialchars($badge['texto']) ?>"
                                                                data-jefe="<?= htmlspecialchars($s['nombre_jefe'] ?? 'Pendiente de aval') ?>"
                                                                data-fechajefe="<?= htmlspecialchars($fechaJefeFmt) ?>"
                                                                data-comjefe="<?= htmlspecialchars($s['comentario_jefe'] ?? 'Sin observaciones registradas') ?>"
                                                                data-rrhh="<?= htmlspecialchars($s['nombre_rrhh'] ?? 'Pendiente de visto bueno') ?>"
                                                                data-fecharrhh="<?= htmlspecialchars($fechaRrhhFmt) ?>"
                                                                data-comrrhh="<?= htmlspecialchars($s['comentario_rrhh'] ?? 'Sin observaciones registradas') ?>"
                                                                data-adjunto="<?= htmlspecialchars($s['archivo_adjunto'] ?? '') ?>">
                                                            <i class="bi bi-eye"></i> Ver Ficha
                                                        </button>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <?php if ($rolActual === 'rrhh'): ?>
                        <!-- Panel Exclusivo RRHH: Saldos de Días del Personal -->
                        <div class="inst-card mb-4" id="seccion-saldos">
                            <div class="inst-card-header d-flex justify-content-between align-items-center">
                                <h6 class="mb-0 fw-bold" style="color: var(--goes-navy);">
                                    <i class="bi bi-people-fill text-success me-1"></i> Control de Saldos de Días · Personal Institucional
                                </h6>
                                <span class="badge bg-success bg-opacity-10 text-success border border-success">Vista Exclusiva RRHH</span>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-sm table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>Código</th>
                                            <th>Colaborador</th>
                                            <th>Unidad</th>
                                            <th>Cargo</th>
                                            <th class="text-end">Saldo Disponible</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($saldosPersonal as $emp): ?>
                                            <tr>
                                                <td class="fw-semibold text-primary"><?= htmlspecialchars($emp['codigo_empleado']) ?></td>
                                                <td class="fw-semibold"><?= htmlspecialchars($emp['nombre']) ?></td>
                                                <td class="text-muted"><?= htmlspecialchars($emp['unidad']) ?></td>
                                                <td class="text-secondary"><?= htmlspecialchars($emp['cargo']) ?></td>
                                                <td class="text-end">
                                                    <span class="badge bg-primary bg-opacity-10 text-primary border border-primary px-2 py-1">
                                                        <?= number_format((float)$emp['dias_disponibles'], 2) ?> días
                                                    </span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="inst-card" id="seccion-bitacora">
                        <div class="inst-card-header d-flex justify-content-between align-items-center">
                            <h6 class="mb-0 fw-bold" style="color: var(--goes-navy);">
                                <i class="bi bi-clock-history text-primary me-1"></i> Bitácora de Auditoría Institucional
                            </h6>
                            <span class="text-muted small">Últimos 10 eventos</span>
                        </div>
                        <div class="p-3">
                            <?php if (empty($bitacora)): ?>
                                <div class="text-muted small">Aún no hay movimientos registrados en bitácora.</div>
                            <?php else: ?>
                                <?php foreach ($bitacora as $b): ?>
                                    <div class="timeline-item small">
                                        <span class="timeline-dot"></span>
                                        <div class="d-flex justify-content-between">
                                            <div>
                                                <span class="badge bg-dark me-1"><?= htmlspecialchars($b['codigo_solicitud']) ?></span>
                                                <strong><?= htmlspecialchars($b['actor']) ?></strong> ·
                                                <span class="text-primary fw-semibold"><?= htmlspecialchars($b['accion']) ?></span>
                                            </div>
                                            <span class="text-muted text-nowrap ms-2"><?= date('d/m/Y H:i', strtotime($b['fecha_registro'])) ?></span>
                                        </div>
                                        <?php if ($b['detalle']): ?>
                                            <div class="text-muted mt-1"><?= htmlspecialchars($b['detalle']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if (in_array($rolActual, ['jefe', 'rrhh'], true)): ?>
    <!-- Modal para que Jefatura o RRHH puedan solicitar su propio permiso si lo necesitan -->
    <div class="modal fade" id="modalNuevaSolicitudRole" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg">
                <div class="modal-header text-white" style="background: var(--goes-navy);">
                    <h6 class="modal-title fw-bold">
                        <i class="bi bi-file-earmark-plus me-1 text-info"></i> Solicitar mi Permiso Personal
                    </h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" enctype="multipart/form-data">
                    <div class="modal-body small">
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Tipo de Permiso / Licencia</label>
                            <select name="tipo_permiso_id" class="form-select form-select-sm select-tipo-permiso" required>
                                <option value="">Seleccione una categoría...</option>
                                <?php foreach ($tiposPermiso as $tp): ?>
                                    <option value="<?= $tp['id'] ?>"
                                            data-comprobante="<?= $tp['requiere_comprobante'] ? '1' : '0' ?>"
                                            data-saldo="<?= $tp['descuenta_saldo'] ? '1' : '0' ?>">
                                        <?= htmlspecialchars($tp['nombre']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text text-primary fw-medium ayuda-tipo-permiso"></div>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-sm-6">
                                <label class="form-label fw-semibold">Inicio de Ausencia</label>
                                <input type="datetime-local" name="fecha_inicio" class="form-control form-control-sm input-fecha-inicio" required>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label fw-semibold">Retorno a Labores</label>
                                <input type="datetime-local" name="fecha_fin" class="form-control form-control-sm input-fecha-fin" required>
                            </div>
                        </div>

                        <div class="alert alert-light border py-2 px-3 mb-3 d-flex justify-content-between align-items-center">
                            <span class="text-muted">Cálculo automático:</span>
                            <strong class="text-dark label-horas-estimadas">0.00 hrs (0.00 días)</strong>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Justificación Institucional / Motivo</label>
                            <textarea name="motivo" rows="3" class="form-control form-control-sm" required></textarea>
                        </div>

                        <div class="mb-0">
                            <label class="form-label fw-semibold">Documento de Respaldo (PDF, JPG, PNG)</label>
                            <input type="file" name="comprobante" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png">
                        </div>
                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" name="crear_solicitud" class="btn btn-primary btn-sm fw-semibold px-3" style="background-color: var(--goes-blue);">
                            <i class="bi bi-send-check me-1"></i> Enviar Solicitud
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Modal: Ficha Técnica del Expediente -->
<div class="modal fade" id="modalDetalleSolicitud" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg overflow-hidden">
            <div class="modal-header text-white py-3" style="background: linear-gradient(90deg, #0b1f3a 0%, #163a6b 100%);">
                <div>
                    <div class="text-info text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.06em;">
                        CONACYT · Expediente Electrónico de Talento Humano
                    </div>
                    <h5 class="modal-title fw-bold mb-0">
                        <i class="bi bi-folder2-open me-1"></i> <span id="det-codigo"></span>
                    </h5>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-4 small">
                <div class="stepper-box mb-4">
                    <div class="step-pill text-success">
                        <span class="step-dot bg-success text-white"><i class="bi bi-check-lg"></i></span>
                        <span>1. Solicitud Registrada</span>
                    </div>
                    <i class="bi bi-chevron-right text-muted"></i>
                    <div class="step-pill">
                        <span class="step-dot bg-secondary text-white" id="step-jefe-dot">2</span>
                        <span>2. Aval Jefatura</span>
                    </div>
                    <i class="bi bi-chevron-right text-muted"></i>
                    <div class="step-pill">
                        <span class="step-dot bg-secondary text-white" id="step-rrhh-dot">3</span>
                        <span>3. Resolución RRHH</span>
                    </div>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <div class="p-3 rounded bg-light border h-100">
                            <div class="text-primary text-uppercase fw-bold mb-1" style="font-size: 0.7rem;">
                                <i class="bi bi-person-vcard me-1"></i> Colaborador Solicitante
                            </div>
                            <div class="fw-bold fs-6 text-dark" id="det-solicitante"></div>
                            <div class="text-muted mb-1">Código: <strong id="det-codemp"></strong></div>
                            <div class="text-secondary" id="det-cargo"></div>
                            <div class="text-muted" id="det-unidad"></div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="p-3 rounded bg-light border h-100">
                            <div class="text-primary text-uppercase fw-bold mb-1" style="font-size: 0.7rem;">
                                <i class="bi bi-calendar-range me-1"></i> Condiciones de la Licencia
                            </div>
                            <div class="fw-bold fs-6 text-dark" id="det-tipo"></div>
                            <div class="mt-1"><strong>Período:</strong> <span id="det-periodo"></span></div>
                            <div><strong>Duración:</strong> <span id="det-horas"></span> hrs · <span class="badge bg-white text-dark border" id="det-impacto"></span></div>
                            <div class="mt-1"><strong>Estado actual:</strong> <span id="det-estado" class="badge bg-primary"></span></div>
                        </div>
                    </div>
                </div>

                <div class="mb-3">
                    <div class="fw-bold text-secondary mb-1">Justificación / Motivo presentado:</div>
                    <div class="p-3 rounded border bg-white text-dark" id="det-motivo"></div>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="p-3 rounded border h-100">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="fw-bold text-dark"><i class="bi bi-person-badge text-primary me-1"></i> Jefatura de Unidad</span>
                                <span class="badge bg-light text-muted border" id="det-fechajefe"></span>
                            </div>
                            <div class="fw-semibold text-secondary" id="det-jefe"></div>
                            <div class="fst-italic text-muted mt-1" id="det-comjefe"></div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="p-3 rounded border h-100">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="fw-bold text-success"><i class="bi bi-building-check me-1"></i> Desarrollo Humano</span>
                                <span class="badge bg-light text-muted border" id="det-fecharrhh"></span>
                            </div>
                            <div class="fw-semibold text-secondary" id="det-rrhh"></div>
                            <div class="fst-italic text-muted mt-1" id="det-comrrhh"></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal-footer bg-light d-flex justify-content-between">
                <div>
                    <a href="#" id="det-btn-adjunto" target="_blank" class="btn btn-outline-secondary btn-sm d-none">
                        <i class="bi bi-paperclip me-1"></i> Ver Comprobante Adjunto
                    </a>
                </div>
                <div class="d-flex gap-2">
                    <a href="#" id="det-btn-boleta" target="_blank" class="btn btn-success btn-sm d-none">
                        <i class="bi bi-printer me-1"></i> Imprimir Boleta Oficial
                    </a>
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.querySelectorAll('form').forEach(form => {
    const selectTipo = form.querySelector('.select-tipo-permiso');
    const ayudaTipo = form.querySelector('.ayuda-tipo-permiso');
    const inicioInput = form.querySelector('.input-fecha-inicio');
    const finInput = form.querySelector('.input-fecha-fin');
    const horasLabel = form.querySelector('.label-horas-estimadas');

    if (selectTipo && ayudaTipo) {
        selectTipo.addEventListener('change', () => {
            const opt = selectTipo.options[selectTipo.selectedIndex];
            if (!opt.value) {
                ayudaTipo.textContent = '';
                return;
            }
            const reqComp = opt.dataset.comprobante === '1';
            const descSaldo = opt.dataset.saldo === '1';
            let msgs = [];
            if (reqComp) msgs.push('Requiere comprobante adjunto.');
            if (descSaldo) msgs.push('Descuenta saldo de días.');
            if (!reqComp && !descSaldo) msgs.push('No descuenta saldo de días.');
            ayudaTipo.textContent = msgs.join(' · ');
        });
    }

    if (inicioInput && finInput && horasLabel) {
        const calc = () => {
            if (!inicioInput.value || !finInput.value) {
                horasLabel.textContent = '0.00 hrs (0.00 días)';
                return;
            }
            const d1 = new Date(inicioInput.value);
            const d2 = new Date(finInput.value);
            const diffHoras = (d2 - d1) / (1000 * 60 * 60);
            if (diffHoras > 0) {
                const dias = diffHoras / 8;
                horasLabel.textContent = `${diffHoras.toFixed(2)} hrs (${dias.toFixed(2)} días)`;
            } else {
                horasLabel.textContent = '0.00 hrs (0.00 días)';
            }
        };
        inicioInput.addEventListener('change', calc);
        finInput.addEventListener('change', calc);
    }
});

const buscador = document.getElementById('buscadorTabla');
if (buscador) {
    buscador.addEventListener('input', function () {
        const termino = this.value.toLowerCase();
        document.querySelectorAll('#tablaSolicitudes tbody tr').forEach(fila => {
            fila.style.display = fila.textContent.toLowerCase().includes(termino) ? '' : 'none';
        });
    });
}

const modalDetalle = document.getElementById('modalDetalleSolicitud');
if (modalDetalle) {
    modalDetalle.addEventListener('show.bs.modal', event => {
        const btn = event.relatedTarget;
        const rawEstado = btn.dataset.rawestado;

        document.getElementById('det-codigo').textContent = btn.dataset.codigo;
        document.getElementById('det-codemp').textContent = btn.dataset.codemp;
        document.getElementById('det-solicitante').textContent = btn.dataset.solicitante;
        document.getElementById('det-cargo').textContent = btn.dataset.cargo;
        document.getElementById('det-unidad').textContent = btn.dataset.unidad;
        document.getElementById('det-tipo').textContent = btn.dataset.tipo;
        document.getElementById('det-periodo').textContent = `${btn.dataset.inicio} → ${btn.dataset.fin}`;
        document.getElementById('det-horas').textContent = btn.dataset.horas;
        document.getElementById('det-impacto').textContent = btn.dataset.impacto;
        document.getElementById('det-estado').textContent = btn.dataset.estado;
        document.getElementById('det-motivo').textContent = btn.dataset.motivo;
        document.getElementById('det-jefe').textContent = btn.dataset.jefe;
        document.getElementById('det-fechajefe').textContent = btn.dataset.fechajefe;
        document.getElementById('det-comjefe').textContent = `"${btn.dataset.comjefe}"`;
        document.getElementById('det-rrhh').textContent = btn.dataset.rrhh;
        document.getElementById('det-fecharrhh').textContent = btn.dataset.fecharrhh;
        document.getElementById('det-comrrhh').textContent = `"${btn.dataset.comrrhh}"`;

        const jefeDot = document.getElementById('step-jefe-dot');
        const rrhhDot = document.getElementById('step-rrhh-dot');
        jefeDot.className = 'step-dot bg-secondary text-white';
        rrhhDot.className = 'step-dot bg-secondary text-white';

        if (rawEstado === 'aprobado_jefe' || rawEstado === 'aprobado') {
            jefeDot.className = 'step-dot bg-success text-white';
        }
        if (rawEstado === 'aprobado') {
            rrhhDot.className = 'step-dot bg-success text-white';
        } else if (rawEstado === 'rechazado') {
            rrhhDot.className = 'step-dot bg-danger text-white';
        }

        const btnAdj = document.getElementById('det-btn-adjunto');
        if (btn.dataset.adjunto) {
            btnAdj.href = 'uploads/' + encodeURIComponent(btn.dataset.adjunto);
            btnAdj.classList.remove('d-none');
        } else {
            btnAdj.classList.add('d-none');
        }

        const btnBol = document.getElementById('det-btn-boleta');
        if (rawEstado === 'aprobado') {
            btnBol.href = 'boleta.php?id=' + btn.dataset.id;
            btnBol.classList.remove('d-none');
        } else {
            btnBol.classList.add('d-none');
        }
    });
}
</script>
</body>
</html>