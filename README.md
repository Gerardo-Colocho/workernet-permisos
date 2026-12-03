# Módulo de Gestión de Permisos — WORKERNET (CONACYT)

## 1. Descripción General
Módulo web desarrollado para gestionar el ciclo completo de solicitudes de permisos laborales y administrativos dentro del sistema **WORKERNET**, con flujo de doble validación (**Jefatura de Unidad → Desarrollo Humano / RRHH**), cálculo de horas, control de saldo de días, bitácora de auditoría y boleta oficial imprimible.

## 2. Arquitectura y Tecnologías Utilizadas
* **Backend:** PHP 8.2 (PDO con consultas preparadas y transacciones)
* **Base de Datos:** MySQL / MariaDB (`workernet_practica`)
* **Frontend:** HTML5, Bootstrap 5.3, Bootstrap Icons y JavaScript
* **Servidor Local:** Apache (XAMPP)

## 3. Modelo de Base de Datos
* `usuarios`: Almacena código de empleado, cargo, correo, rol (`empleado`, `jefe`, `rrhh`), unidad y saldo de días disponibles.
* `tipos_permiso`: Catálogo institucional con indicadores `requiere_comprobante` y `descuenta_saldo`.
* `solicitudes_permiso`: Registra código `PER-YYYY-NNNN`, rango de fechas/horas, motivo, adjunto, estados (`pendiente`, `aprobado_jefe`, `aprobado`, `rechazado`), revisiones de jefatura y RRHH.
* `historial_permisos`: Bitácora de auditoría de creación, avales, aprobaciones y rechazos.

## 4. Estructura del Proyecto
```text
workernet_permisos/
├── config/
│   ├── db.php
│   └── helpers.php
├── uploads/
├── boleta.php
├── index.php
├── login.php
├── logout.php
└── README.md