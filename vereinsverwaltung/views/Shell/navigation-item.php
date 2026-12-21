<?php declare(strict_types=1); ?>
<a class="nav-link <?= $entry['id']===$menuKey?'active':'' ?>" <?= $entry['id']===$menuKey?'aria-current="page"':'' ?> href="<?= e(url($entry['route']).(($entry['anchor']??'')==='connections'?'#connections':'')) ?>"><?= e($entry['label']) ?></a>
