<?php
// boleta.php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/helpers.php';

$usuarioActual = verificarSesion($pdo);
$id = (int) ($_GET['id'] ?? 0);

$sql = "SELECT s.*,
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
        LEFT JOIN usuarios r ON s.rrhh_id = r.id
        WHERE s.id = ? LIMIT 1";
$stmt = $pdo->prepare($sql);
$stmt->execute([$id]);
$s = $stmt->fetch();

if (!$s) {
    die("Solicitud no encontrada.");
}

$diasEquivalentes = round((float)$s['horas_solicitadas'] / 8, 2);
$hashVerificacion = strtoupper(substr(hash('sha256', $s['codigo_solicitud'] . '|' . $s['codigo_empleado'] . '|' . $s['creado_en']), 0, 16));
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Boleta Oficial · <?= htmlspecialchars($s['codigo_solicitud']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        body {
            background: #e9eef5;
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            color: #1e293b;
        }
        .boleta-sheet {
            max-width: 820px;
            margin: 24px auto 40px;
            background: #fff;
            border: 1px solid #cbd5e1;
            box-shadow: 0 12px 32px rgba(11, 31, 58, 0.12);
            overflow: hidden;
        }
        .boleta-banner {
            background: linear-gradient(90deg, #0b1f3a 0%, #163a6b 100%);
            color: #fff;
            padding: 24px 32px;
            border-bottom: 4px solid #38bdf8;
        }
        .boleta-body {
            padding: 28px 32px 34px;
        }
        .section-label {
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            font-weight: 700;
            color: #163a6b;
            border-bottom: 1px solid #dce4ee;
            padding-bottom: 4px;
            margin-bottom: 10px;
        }
        .info-table td {
            padding: 6px 10px;
            border: 1px solid #dce4ee;
            font-size: 0.86rem;
        }
        .info-table td.lbl {
            background: #f8fafc;
            font-weight: 600;
            color: #334155;
            width: 22%;
        }
        .firma-box {
            border: 1px solid #dce4ee;
            border-radius: 8px;
            padding: 14px 10px 10px;
            background: #fafcff;
            height: 100%;
        }
        .firma-linea {
            border-top: 1px solid #64748b;
            margin-top: 34px;
            padding-top: 6px;
        }
        .sello-validacion {
            border: 1px dashed #94a3b8;
            background: #f8fafc;
            border-radius: 8px;
            padding: 10px 14px;
            font-size: 0.76rem;
            color: #475569;
        }
        @media print {
            body { background: #fff; }
            .boleta-sheet {
                margin: 0;
                border: none;
                box-shadow: none;
                max-width: 100%;
            }
            .boleta-banner {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>

<div class="container text-center mt-3 no-print">
    <button onclick="window.print()" class="btn btn-primary btn-sm px-3 fw-semibold">
        <i class="bi bi-printer me-1"></i> Imprimir / Guardar en PDF
    </button>
    <a href="index.php" class="btn btn-outline-secondary btn-sm px-3">
        <i class="bi bi-arrow-left me-1"></i> Volver al Panel
    </a>
</div>

<div class="boleta-sheet">
    <!-- Encabezado Oficial GOES / CONACYT -->
    <div class="boleta-banner d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <div class="text-info text-uppercase fw-bold" style="font-size: 0.72rem; letter-spacing: 0.08em;">
                Gobierno de El Salvador · Consejo Nacional de Ciencia y Tecnología (CONACYT)
            </div>
            <h4 class="fw-bold mb-0 mt-1">BOLETA OFICIAL DE PERMISO Y LICENCIA</h4>
            <div class="text-white-50 small">Sistema Integrado WORKERNET · Departamento de Desarrollo Humano</div>
        </div>
        <div class="text-end">
            <div class="bg-white text-dark fw-bold px-3 py-1 rounded fs-6">
                <?= htmlspecialchars($s['codigo_solicitud']) ?>
            </div>
            <div class="mt-1">
                <span class="badge <?= $s['estado'] === 'aprobado' ? 'bg-success' : 'bg-warning text-dark' ?>">
                    ESTADO: <?= strtoupper(htmlspecialchars($s['estado'])) ?>
                </span>
            </div>
        </div>
    </div>

    <div class="boleta-body">
        <!-- I. Datos del Colaborador -->
        <div class="section-label">I. Identificación del Colaborador</div>
        <table class="table info-table mb-4">
            <tr>
                <td class="lbl">Nombre Completo:</td>
                <td colspan="3" class="fw-bold"><?= htmlspecialchars($s['solicitante']) ?></td>
            </tr>
            <tr>
                <td class="lbl">Código Empleado:</td>
                <td><?= htmlspecialchars($s['codigo_empleado']) ?></td>
                <td class="lbl">Cargo Funcional:</td>
                <td><?= htmlspecialchars($s['cargo']) ?></td>
            </tr>
            <tr>
                <td class="lbl">Unidad / Área:</td>
                <td colspan="3"><?= htmlspecialchars($s['unidad']) ?></td>
            </tr>
        </table>

        <!-- II. Detalle de la Licencia -->
        <div class="section-label">II. Detalle del Permiso o Licencia Solicitada</div>
        <table class="table info-table mb-4">
            <tr>
                <td class="lbl">Tipo de Permiso:</td>
                <td class="fw-semibold"><?= htmlspecialchars($s['tipo_permiso']) ?></td>
                <td class="lbl">Afectación Saldo:</td>
                <td><?= $s['descuenta_saldo'] ? "Descuenta {$diasEquivalentes} días" : 'No descuenta saldo' ?></td>
            </tr>
            <tr>
                <td class="lbl">Inicio Ausencia:</td>
                <td><?= date('d/m/Y H:i', strtotime($s['fecha_inicio'])) ?></td>
                <td class="lbl">Retorno Labores:</td>
                <td><?= date('d/m/Y H:i', strtotime($s['fecha_fin'])) ?></td>
            </tr>
            <tr>
                <td class="lbl">Duración Total:</td>
                <td><strong><?= number_format((float)$s['horas_solicitadas'], 2) ?> horas</strong> (<?= $diasEquivalentes ?> días laborales)</td>
                <td class="lbl">Fecha Registro:</td>
                <td><?= date('d/m/Y H:i', strtotime($s['creado_en'])) ?></td>
            </tr>
            <tr>
                <td class="lbl">Justificación:</td>
                <td colspan="3"><?= nl2br(htmlspecialchars($s['motivo'])) ?></td>
            </tr>
        </table>

        <!-- III. Firmas y Validaciones -->
        <div class="section-label">III. Autorizaciones y Visto Bueno Institucional</div>
        <div class="row g-3 text-center mb-4 small">
            <div class="col-4">
                <div class="firma-box">
                    <div class="text-muted" style="font-size: 0.72rem;">Registrado electrónicamente</div>
                    <div class="text-muted" style="font-size: 0.72rem;"><?= date('d/m/Y H:i', strtotime($s['creado_en'])) ?></div>
                    <div class="firma-linea">
                        <div class="fw-bold"><?= htmlspecialchars($s['solicitante']) ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;">Colaborador Solicitante</div>
                    </div>
                </div>
            </div>
            <div class="col-4">
                <div class="firma-box">
                    <div class="text-muted" style="font-size: 0.72rem;">
                        <?= $s['fecha_revision_jefe'] ? 'Avalado: ' . date('d/m/Y H:i', strtotime($s['fecha_revision_jefe'])) : 'Sin aval registrado' ?>
                    </div>
                    <div class="firma-linea">
                        <div class="fw-bold"><?= htmlspecialchars($s['nombre_jefe'] ?? 'No requerido / Pendiente') ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;">Jefatura de Unidad</div>
                    </div>
                </div>
            </div>
            <div class="col-4">
                <div class="firma-box">
                    <div class="text-success fw-semibold" style="font-size: 0.72rem;">
                        <?= $s['fecha_revision_rrhh'] ? 'Aprobado: ' . date('d/m/Y H:i', strtotime($s['fecha_revision_rrhh'])) : 'Pendiente RRHH' ?>
                    </div>
                    <div class="firma-linea">
                        <div class="fw-bold"><?= htmlspecialchars($s['nombre_rrhh'] ?? 'Pendiente') ?></div>
                        <div class="text-muted" style="font-size: 0.75rem;">Desarrollo Humano (RRHH)</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Sello de verificación electrónica -->
        <div class="sello-validacion d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <i class="bi bi-patch-check-fill text-primary me-1"></i>
                <strong>Documento generado por WORKERNET · CONACYT</strong> — Válido para control interno de asistencia y expediente personal.
            </div>
            <div class="font-monospace">
                Código Verificación: <strong><?= $hashVerificacion ?></strong>
            </div>
        </div>
    </div>
</div>

</body>
</html>