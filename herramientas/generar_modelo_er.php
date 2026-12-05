<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Lee el SQL como texto. No se conecta a MySQL ni ejecuta instrucciones SQL.
$base = dirname(__DIR__);
$sql = file_get_contents($base . '/database/psicologia_db.sql');
if ($sql === false) {
    throw new RuntimeException('No se pudo leer el esquema SQL.');
}
preg_match_all('/^CREATE TABLE `([^`]+)` \(\R(.*?)^\) ENGINE=/ms', $sql, $matches, PREG_SET_ORDER);
$tables = [];
$relations = [];
$names = static function (string $value): array {
    preg_match_all('/`([^`]+)`/', $value, $found);
    return $found[1];
};
foreach ($matches as $match) {
    [$unused, $name, $body] = $match;
    preg_match('/PRIMARY KEY \(([^\r\n]+)\)/', $body, $primary);
    $table = ['columns' => [], 'pk' => $names($primary[1] ?? ''), 'unique' => [], 'fks' => []];
    preg_match_all('/^  `([^`]+)` (.+)$/m', $body, $columns, PREG_SET_ORDER);
    foreach ($columns as $column) {
        $definition = rtrim(trim($column[2]), ',');
        preg_match('/^(\w+(?:\([^)]*\))?(?: unsigned)?)/', $definition, $type);
        $table['columns'][$column[1]] = [
            'definition' => $definition,
            'type' => $type[1],
            'nullable' => !str_contains($definition, 'NOT NULL'),
        ];
    }
    preg_match_all('/UNIQUE KEY `([^`]+)` \(([^\r\n]+)\)/', $body, $unique, PREG_SET_ORDER);
    foreach ($unique as $key) {
        $table['unique'][$key[1]] = $names($key[2]);
    }
    preg_match_all('/CONSTRAINT `([^`]+)` FOREIGN KEY \(([^)]+)\) REFERENCES `([^`]+)` \(([^)]+)\)([^\r\n]*)/', $body, $foreign, PREG_SET_ORDER);
    foreach ($foreign as $fk) {
        $relation = ['name' => $fk[1], 'child' => $name, 'columns' => $names($fk[2]),
            'parent' => $fk[3], 'references' => $names($fk[4]), 'actions' => trim($fk[5], " ,\r\n")];
        $table['fks'][] = $relation;
        $relations[] = $relation;
    }
    $tables[$name] = $table;
}
if (!$tables) {
    throw new RuntimeException('No se encontraron tablas CREATE TABLE.');
}
foreach ($relations as &$relation) {
    $table = $tables[$relation['child']];
    foreach ($relation['columns'] as $index => $column) {
        if (!isset($table['columns'][$column], $tables[$relation['parent']]['columns'][$relation['references'][$index]])) {
            throw new RuntimeException('Referencia inválida: ' . $relation['name']);
        }
    }
    $relation['optional'] = (bool) array_filter($relation['columns'], static fn($col) => $table['columns'][$col]['nullable']);
    $relation['one'] = false;
    foreach (array_merge([$table['pk']], array_values($table['unique'])) as $key) {
        if ($key && !array_diff($key, $relation['columns'])) {
            $relation['one'] = true;
        }
    }
    $relation['identifying'] = !array_diff($relation['columns'], $table['pk']);
}
unset($relation);
$flags = static function (array $table, string $column): array {
    $result = in_array($column, $table['pk'], true) ? ['PK'] : [];
    foreach ($table['fks'] as $fk) {
        if (in_array($column, $fk['columns'], true)) {
            $result[] = 'FK';
            break;
        }
    }
    if (in_array([$column], array_values($table['unique']), true)) {
        $result[] = 'UK';
    }
    return $result;
};

// Mermaid: los comentarios de atributos conservan la declaración SQL completa.
$mermaid = "erDiagram\n    %% Fuente: database/psicologia_db.sql; solo tablas y claves declaradas.\n";
$mermaid .= "    %% PK: primaria; FK: foránea; UK: única individual.\n";
$mermaid .= "    %% Las claves compuestas se documentan junto a cada entidad.\n";
foreach ($tables as $name => $table) {
    $mermaid .= "\n    $name {\n";
    foreach ($table['columns'] as $column => $data) {
        preg_match('/^\w+/', $data['type'], $simpleType);
        $keys = $flags($table, $column);
        $keysText = $keys ? ' ' . implode(', ', $keys) : '';
        $comment = str_replace('"', "'", $data['definition']);
        $mermaid .= "        {$simpleType[0]} $column$keysText \"$comment\"\n";
    }
    $mermaid .= "    }\n";
    foreach ($table['unique'] as $key => $cols) {
        $mermaid .= '    %% ' . $key . ': UNIQUE (' . implode(', ', $cols) . ")\n";
    }
}
$mermaid .= "\n    %% La etiqueta indica la FK del hijo; opcionalidad inferida de NULL.\n";
foreach ($relations as $r) {
    $left = $r['optional'] ? '|o' : '||';
    $right = $r['one'] ? 'o|' : 'o{';
    $line = $r['identifying'] ? '--' : '..';
    $mermaid .= "    {$r['parent']} $left$line$right {$r['child']} : \"" . implode(', ', $r['columns']) . "\"\n";
}

// PlantUML: notación Information Engineering y declaraciones SQL completas.
$plantuml = <<<'PUML'
@startuml MODELO_ENTIDAD_RELACION
' Fuente: database/psicologia_db.sql. No se ejecuta SQL.
title Modelo entidad-relación — Sistema de Psicología
hide circle
skinparam classAttributeIconSize 0
skinparam linetype ortho
skinparam shadowing false
skinparam nodesep 45
skinparam ranksep 70
skinparam backgroundColor #FFFFFF
skinparam class {
    BackgroundColor #F8FAFC
    BorderColor #64748B
    HeaderBackgroundColor #DAE8FC
}

legend left
  PK = clave primaria; FK = clave foránea; UK = única individual.
  Todos los atributos PK de una entidad forman una sola clave primaria.
  * = atributo obligatorio (NOT NULL).
  1 = exactamente uno; 0..1 = opcional; 0..* = cero o muchos.
  Línea continua = la FK integra la PK del hijo.
  Línea discontinua = las demás relaciones.
  La etiqueta de cada relación indica la FK del hijo.
  UNIQUE(a, b) = unicidad conjunta, no individual.
  Se incluyen todas las tablas; las vistas SQL son consultas derivadas.
endlegend

PUML;
foreach ($tables as $name => $table) {
    $plantuml .= "\nentity \"$name\" as $name {\n";
    foreach ($table['columns'] as $column => $data) {
        $keys = $flags($table, $column);
        $keysText = $keys ? ' <<' . implode(', ', $keys) . '>>' : '';
        $required = $data['nullable'] ? '' : '* ';
        // {field} evita interpretar current_timestamp() y tipos SQL como métodos.
        $plantuml .= "    {field} $required$column : {$data['definition']}$keysText\n";
    }
    $plantuml .= "}\n";
    $compositeUnique = array_filter($table['unique'], static fn($cols) => count($cols) > 1);
    if ($compositeUnique) {
        $plantuml .= "note right of $name\n";
        foreach ($compositeUnique as $cols) {
            $plantuml .= '  UNIQUE (' . implode(', ', $cols) . ")\n";
        }
        $plantuml .= "end note\n";
    }
}
$plantuml .= "\n' Relaciones según las claves foráneas declaradas en el SQL.\n";
foreach ($relations as $r) {
    $left = $r['optional'] ? '|o' : '||';
    $right = $r['one'] ? 'o|' : 'o{';
    $line = $r['identifying'] ? '--' : '..';
    $plantuml .= "{$r['parent']} $left$line$right {$r['child']} : " . implode(', ', $r['columns']) . "\n";
}
$plantuml .= "\n@enduml\n";

// draw.io sin compresión: entidades, atributos y conectores editables.
$xml = new DOMDocument('1.0', 'UTF-8');
$xml->formatOutput = true;
$file = $xml->appendChild($xml->createElement('mxfile'));
$file->setAttribute('host', 'app.diagrams.net');
$file->setAttribute('type', 'device');
$element = static function (DOMNode $parent, string $tag, array $attrs) use ($xml): DOMElement {
    $node = $parent->appendChild($xml->createElement($tag));
    foreach ($attrs as $key => $value) {
        $node->setAttribute($key, (string) $value);
    }
    return $node;
};
$html = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$groups = [
    'Seguridad y soporte' => ['roles', 'usuarios', 'modulos', 'permisos', 'auditoria', 'esquema_migraciones_normalizadas'],
    'Estudiantes y docencia' => ['cursos', 'paralelos', 'secciones', 'estudiantes', 'historial_academico', 'responsables', 'estudiante_responsables', 'docentes', 'materias', 'docente_materias'],
    'Derivaciones y citas' => ['categorias_derivacion', 'derivacion_categorias', 'derivaciones', 'derivacion_evidencias', 'citas'],
    'Archivo clínico' => ['historias_clinicas', 'historia_familiares', 'grupos_opciones_historia', 'opciones_historia', 'historia_opciones', 'historia_anexos'],
    'Informes' => ['informes', 'informe_individual', 'informe_resumen', 'informes_secuencia'],
];
$covered = array_merge(...array_values($groups));
if (count($covered) !== count($tables) || array_diff(array_keys($tables), $covered)) {
    throw new RuntimeException('Actualizar los grupos para incluir todas las tablas del SQL.');
}
$pages = ['01 - Modelo completo' => $groups];
$pages['02 - Seguridad'] = [
    'Cuentas' => ['roles', 'usuarios', 'docentes'],
    'Autorización' => ['modulos', 'permisos'],
    'Trazabilidad y soporte' => ['auditoria', 'esquema_migraciones_normalizadas'],
];
$pages['03 - Estudiantes y docencia'] = [
    'Organización académica' => ['cursos', 'paralelos', 'secciones'],
    'Estudiantes e historial' => ['estudiantes', 'historial_academico', 'estudiante_responsables', 'responsables'],
    'Docentes y materias' => ['usuarios', 'docentes', 'docente_materias', 'materias'],
];
$pages['04 - Derivaciones y citas'] = [
    'Personas' => ['usuarios', 'docentes', 'estudiantes'],
    'Atención' => ['derivaciones', 'citas'],
    'Clasificación y evidencias' => ['materias', 'categorias_derivacion', 'derivacion_categorias', 'derivacion_evidencias'],
];
$pages['05 - Archivo clínico'] = [
    'Origen y autoría' => ['usuarios', 'estudiantes', 'derivaciones', 'citas'],
    'Historia y anexos' => ['historias_clinicas', 'historia_anexos', 'historia_familiares'],
    'Opciones clínicas' => ['grupos_opciones_historia', 'opciones_historia', 'historia_opciones'],
];
$pages['06 - Informes'] = [
    'Cabecera y resumen' => ['usuarios', 'informes', 'informe_resumen', 'informes_secuencia'],
    'Detalle y estudiante' => ['informe_individual', 'estudiantes'],
    'Origen del detalle' => ['historias_clinicas', 'historia_anexos', 'derivaciones'],
];
$colors = ['#dae8fc', '#d5e8d4', '#fff2cc', '#e1d5e7', '#f8cecc'];
$tableWidth = 450;
$columnStep = 610;
$rowTotal = 0;
foreach ($tables as $table) {
    $rowTotal += count($table['columns']);
}
foreach ($pages as $pageName => $columns) {
    $diagram = $element($file, 'diagram', ['id' => 'page-' . substr($pageName, 0, 2), 'name' => $pageName]);
    $model = $element($diagram, 'mxGraphModel', ['dx' => 1200, 'dy' => 800, 'grid' => 1, 'gridSize' => 10,
        'guides' => 1, 'tooltips' => 1, 'connect' => 1, 'arrows' => 1, 'fold' => 1, 'page' => 0,
        'pageScale' => 1, 'pageWidth' => 1169, 'pageHeight' => 827, 'math' => 0, 'shadow' => 0]);
    $root = $element($model, 'root', []);
    $element($root, 'mxCell', ['id' => '0']);
    $element($root, 'mxCell', ['id' => '1', 'parent' => '0']);
    $vertex = static function (string $id, string $value, string $style, string $parent, int $x, int $y, int $w, int $h) use ($element, $root): DOMElement {
        $cell = $element($root, 'mxCell', ['id' => $id, 'value' => $value, 'style' => $style, 'parent' => $parent, 'vertex' => 1]);
        $element($cell, 'mxGeometry', ['x' => $x, 'y' => $y, 'width' => $w, 'height' => $h, 'as' => 'geometry']);
        return $cell;
    };
    $totalWidth = count($columns) * $columnStep;
    $vertex('title', $html('Psicología — ' . $pageName), 'text;html=1;align=left;fontSize=26;fontStyle=1;', '1', 40, 20, $totalWidth, 40);
    $legend = 'Fuente: database/psicologia_db.sql | ' . count($tables) . ' tablas, ' . $rowTotal . ' atributos y ' . count($relations) . ' FK en el modelo completo.<br>'
        . 'PK = clave primaria · FK = clave foránea · UK = única individual · AI = autoincremento · GEN = generado.<br>'
        . 'NULL = opcional · NOT NULL = obligatorio · UNIQUE(a, b) es unicidad conjunta. Cardinalidades: 1, 0..1 y 0..*.<br>'
        . 'Línea continua: la FK integra la PK del hijo. Línea discontinua: las demás relaciones. Etiqueta = FK del hijo.<br>'
        . 'Las pestañas temáticas repiten entidades y muestran las FK cuyos dos extremos están incluidos. Vistas SQL: consultas, no entidades adicionales.';
    $vertex('legend', $legend, 'text;html=1;align=left;verticalAlign=top;fontSize=13;whiteSpace=wrap;', '1', 40, 70, $totalWidth - 80, 110);
    $positions = [];
    $groupIndex = 0;
    foreach ($columns as $group => $tableNames) {
        $x = 60 + $groupIndex * $columnStep;
        $y = 240;
        $color = $colors[$groupIndex % count($colors)];
        $vertex('group-' . $groupIndex, $html($group), 'rounded=1;html=1;fontSize=17;fontStyle=1;fillColor=' . $color . ';strokeColor=none;', '1', $x, 190, $tableWidth, 35);
        foreach ($tableNames as $name) {
            $table = $tables[$name];
            $rows = [];
            $height = 34;
            foreach ($table['columns'] as $column => $data) {
                $keys = $flags($table, $column);
                $extra = ($keys ? implode(', ', $keys) . ' · ' : '') . $column;
                $detail = $data['type'] . ' · ' . ($data['nullable'] ? 'NULL' : 'NOT NULL');
                if (str_contains($data['definition'], 'AUTO_INCREMENT')) {
                    $detail .= ' · AI';
                }
                if (str_contains($data['definition'], 'GENERATED ALWAYS')) {
                    $detail .= ' · GEN';
                }
                $rowHeight = mb_strlen($detail) > 66 ? 62 : 44;
                $value = '<b>' . $html($extra) . '</b><br><span style="font-size:11px;color:#475569">' . $html($detail) . '</span>';
                $rows[] = [$column, $value, $height, $rowHeight, $keys];
                $height += $rowHeight;
            }
            $footer = [];
            foreach ($table['unique'] as $key => $cols) {
                if (count($cols) > 1) {
                    $footer[] = 'UNIQUE (' . implode(', ', $cols) . ')';
                }
            }
            $footerHeight = $footer ? 12 + array_sum(array_map(static fn($text) => (int) ceil(mb_strlen($text) / 63) * 17, $footer)) : 0;
            $vertex($name, $html($name), 'swimlane;html=1;startSize=34;horizontal=1;container=1;collapsible=0;rounded=0;whiteSpace=wrap;align=left;spacingLeft=10;fontSize=16;fontStyle=1;fillColor=' . $color . ';swimlaneFillColor=#ffffff;strokeColor=#64748b;', '1', $x, $y, $tableWidth, $height + $footerHeight);
            foreach ($rows as [$column, $value, $offset, $h, $keys]) {
                $fill = in_array('PK', $keys, true) ? '#f1f5f9' : '#ffffff';
                $vertex($name . '.' . $column, $value, 'text;html=1;whiteSpace=wrap;overflow=hidden;align=left;verticalAlign=middle;spacingLeft=10;spacingRight=8;fontSize=13;fillColor=' . $fill . ';strokeColor=#e2e8f0;', $name, 0, $offset, $tableWidth, $h);
            }
            if ($footer) {
                $vertex($name . '.unique', implode('<br>', array_map($html, $footer)), 'text;html=1;whiteSpace=wrap;align=left;verticalAlign=middle;spacingLeft=10;fontSize=11;fontColor=#475569;fillColor=#f8fafc;', $name, 0, $height, $tableWidth, $footerHeight);
            }
            $positions[$name] = [$x, $y];
            $y += $height + $footerHeight + 80;
        }
        ++$groupIndex;
    }
    foreach ($relations as $r) {
        if (!isset($positions[$r['parent']], $positions[$r['child']])) {
            continue;
        }
        $id = 'rel-' . $r['name'];
        $start = $r['optional'] ? 'ERzeroToOne' : 'ERmandOne';
        $end = $r['one'] ? 'ERzeroToOne' : 'ERzeroToMany';
        $style = 'edgeStyle=orthogonalEdgeStyle;rounded=0;html=1;jettySize=30;orthogonalLoop=1;'
            . 'startArrow=' . $start . ';endArrow=' . $end . ';startSize=15;endSize=15;'
            . 'dashed=' . ($r['identifying'] ? '0' : '1') . ';strokeColor=#64748b;fontSize=10;labelBackgroundColor=#ffffff;';
        $edge = $element($root, 'mxCell', ['id' => $id, 'value' => $html(implode(', ', $r['columns'])), 'style' => $style,
            'parent' => '1', 'edge' => 1, 'source' => $r['parent'] . '.' . $r['references'][0], 'target' => $r['child'] . '.' . $r['columns'][0]]);
        $element($edge, 'mxGeometry', ['relative' => 1, 'as' => 'geometry']);
        foreach ([[-0.85, $r['optional'] ? '0..1' : '1'], [0.85, $r['one'] ? '0..1' : '0..*']] as $index => [$fraction, $label]) {
            $cell = $element($root, 'mxCell', ['id' => $id . '-card-' . $index, 'value' => $label, 'style' => 'edgeLabel;html=1;align=center;verticalAlign=middle;resizable=0;fontSize=11;labelBackgroundColor=#ffffff;', 'vertex' => 1, 'connectable' => 0, 'parent' => $id]);
            $geometry = $element($cell, 'mxGeometry', ['x' => $fraction, 'y' => 14, 'relative' => 1, 'as' => 'geometry']);
            $element($geometry, 'mxPoint', ['x' => 0, 'y' => 0, 'as' => 'offset']);
        }
    }
}
$drawioPath = $base . '/documentacion/MODELO_ENTIDAD_RELACION.drawio';
$mermaidPath = $base . '/documentacion/MODELO_ENTIDAD_RELACION.mmd';
$plantumlPath = $base . '/documentacion/MODELO_ENTIDAD_RELACION.puml';
if (!is_dir(dirname($drawioPath)) && !mkdir(dirname($drawioPath), 0750, true) && !is_dir(dirname($drawioPath))) {
    throw new RuntimeException('No se pudo crear la carpeta documentacion.');
}
if ($xml->save($drawioPath) === false || file_put_contents($mermaidPath, $mermaid) === false
    || file_put_contents($plantumlPath, $plantuml) === false) {
    throw new RuntimeException('No se pudieron guardar los diagramas.');
}
printf("Generado: %d entidades, %d atributos, %d relaciones; %d páginas draw.io; Mermaid y PlantUML.\n", count($tables), $rowTotal, count($relations), count($pages));
