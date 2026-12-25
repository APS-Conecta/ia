<?php
declare(strict_types=1);
/** The SPA host: everything renders inside this one mount point. The fallback line is replaced
 * by the app on a clean boot and left standing when the bundle never mounts (farmacia's shape).
 */
?>
<div id="ia" data-pieces-key="<?php p($_['piecesKey']); ?>">Si este mensaje no desaparece, «IA» no pudo cargar: avisa al administrador.</div>
