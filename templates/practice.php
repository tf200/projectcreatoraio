<?php

declare(strict_types=1);

use OCP\Util;

// The guided tour's practice page, shown in a frame over the project pages.
Util::addTranslations('projectcreatoraio');
Util::addScript('projectcreatoraio', 'projectcreatoraio-practice');
Util::addStyle('projectcreatoraio', 'projectcreatoraio-practice');
?>
<!-- The plain page has no Nextcloud header, where the project pages put their keyboard skip links;
     the layout wraps this in its own #content, so the app mounts on its own element. -->
<div id="skip-actions"></div>
<div id="pc-practice-root"></div>
