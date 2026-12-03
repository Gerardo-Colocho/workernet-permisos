<?php
// config/excel_xlsx.php
// Generador nativo de archivos .xlsx reales (OpenXML) sin advertencias de Excel

function descargarExcelNativo(string $nombreArchivo, array $tituloBanner, array $encabezados, array $filas): void
{
    if (!class_exists('ZipArchive')) {
        die('La extensión ZipArchive de PHP no está habilitada en php.ini.');
    }

    $colLetra = function (int $index): string {
        $letra = '';
        while ($index >= 0) {
            $letra = chr($index % 26 + 65) . $letra;
            $index = intdiv($index, 26) - 1;
        }
        return $letra;
    };

    $xmlEsc = fn($val): string => htmlspecialchars((string) $val, ENT_XML1 | ENT_QUOTES, 'UTF-8');

    $numCols = count($encabezados);
    $ultimaCol = $colLetra($numCols - 1);

    // Calcular anchos óptimos de columna
    $anchos = array_map(fn($h) => mb_strlen((string) $h) + 5, $encabezados);
    foreach ($filas as $fila) {
        foreach (array_values($fila) as $i => $valor) {
            $len = mb_strlen((string) $valor) + 4;
            if ($len > ($anchos[$i] ?? 12)) {
                $anchos[$i] = min($len, 45);
            }
        }
    }

    $colsXml = '<cols>';
    foreach ($anchos as $idx => $w) {
        $colNum = $idx + 1;
        $colsXml .= "<col min=\"{$colNum}\" max=\"{$colNum}\" width=\"{$w}\" customWidth=\"1\"/>";
    }
    $colsXml .= '</cols>';

    // Construir filas de la hoja
    $rowsXml = '';

    // Fila 1: Banner institucional
    $rowsXml .= '<row r="1" ht="26" customHeight="1">';
    $rowsXml .= '<c r="A1" t="inlineStr" s="1"><is><t>' . $xmlEsc($tituloBanner[0] ?? '') . '</t></is></c>';
    for ($c = 1; $c < $numCols; $c++) {
        $rowsXml .= '<c r="' . $colLetra($c) . '1" s="1"/>';
    }
    $rowsXml .= '</row>';

    // Fila 2: Subtítulo / Fecha generación
    $rowsXml .= '<row r="2" ht="20" customHeight="1">';
    $rowsXml .= '<c r="A2" t="inlineStr" s="2"><is><t>' . $xmlEsc($tituloBanner[1] ?? '') . '</t></is></c>';
    for ($c = 1; $c < $numCols; $c++) {
        $rowsXml .= '<c r="' . $colLetra($c) . '2" s="2"/>';
    }
    $rowsXml .= '</row>';

    // Fila 3: Encabezados de tabla
    $rowsXml .= '<row r="3" ht="22" customHeight="1">';
    foreach ($encabezados as $c => $titulo) {
        $ref = $colLetra($c) . '3';
        $rowsXml .= "<c r=\"{$ref}\" t=\"inlineStr\" s=\"3\"><is><t>" . $xmlEsc($titulo) . "</t></is></c>";
    }
    $rowsXml .= '</row>';

    // Filas de datos (desde fila 4)
    $rowNum = 4;
    foreach ($filas as $fila) {
        $rowsXml .= "<row r=\"{$rowNum}\" ht=\"19\" customHeight=\"1\">";
        foreach (array_values($fila) as $c => $valor) {
            $ref = $colLetra($c) . $rowNum;
            if (is_int($valor) || is_float($valor)) {
                $rowsXml .= "<c r=\"{$ref}\" s=\"4\"><v>{$valor}</v></c>";
            } else {
                $rowsXml .= "<c r=\"{$ref}\" t=\"inlineStr\" s=\"4\"><is><t>" . $xmlEsc($valor) . "</t></is></c>";
            }
        }
        $rowsXml .= '</row>';
        $rowNum++;
    }

    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  ' . $colsXml . '
  <sheetData>' . $rowsXml . '</sheetData>
  <mergeCells count="2">
    <mergeCell ref="A1:' . $ultimaCol . '1"/>
    <mergeCell ref="A2:' . $ultimaCol . '2"/>
  </mergeCells>
</worksheet>';

    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="4">
    <font><sz val="11"/><name val="Calibri"/></font>
    <font><b/><sz val="12"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>
    <font><i/><sz val="10"/><color rgb="FF334155"/><name val="Calibri"/></font>
    <font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>
  </fonts>
  <fills count="5">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF0B1F3A"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFEEF2F7"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF163A6B"/></patternFill></fill>
  </fills>
  <borders count="2">
    <border/>
    <border>
      <left style="thin"><color rgb="FFCBD5E1"/></left>
      <right style="thin"><color rgb="FFCBD5E1"/></right>
      <top style="thin"><color rgb="FFCBD5E1"/></top>
      <bottom style="thin"><color rgb="FFCBD5E1"/></bottom>
    </border>
  </borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="5">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment vertical="center"/></xf>
    <xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment vertical="center"/></xf>
    <xf numFmtId="0" fontId="3" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"><alignment vertical="center"/></xf>
  </cellXfs>
</styleSheet>';

    $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>';

    $relsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>';

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets><sheet name="Reporte Permisos" sheetId="1" r:id="rId1"/></sheets>
</workbook>';

    $workbookRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>';

    $tmpFile = tempnam(sys_get_temp_dir(), 'xlsx_');
    $zip = new ZipArchive();
    $zip->open($tmpFile, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', $contentTypesXml);
    $zip->addFromString('_rels/.rels', $relsXml);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRelsXml);
    $zip->addFromString('xl/styles.xml', $stylesXml);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
    header('Content-Length: ' . filesize($tmpFile));
    header('Cache-Control: max-age=0');
    readfile($tmpFile);
    unlink($tmpFile);
    exit;
}