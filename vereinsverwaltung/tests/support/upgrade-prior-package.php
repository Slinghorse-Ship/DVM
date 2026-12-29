<?php declare(strict_types=1);
/** The historic installation contains retired configuration. Keep its original ZIP outside releases. */
function ownUpgradePriorPackage(string $repository,string $directory): string
{
    if (getenv('KH_NATIVE_CI')!=='1') throw new RuntimeException('Synthetic package fixture only.');
    require_once $repository.'/distribution/src/PackageStore.php';
    $archive = getenv('DVM_UPGRADE_PRIOR_ZIP');
    if (!$archive || !str_starts_with($archive, '/') || !is_file($archive) || !is_readable($archive)) {
        throw new RuntimeException('Für die Upgrade-Prüfung fehlt das alte Originalpaket. DVM_UPGRADE_PRIOR_ZIP auf den lokalen ZIP-Pfad setzen (docs/PAKET-UPGRADE.md).');
    }
    $target = $directory.'/prior-package';
    PackageStore::extract($archive, $target, 'zip');

    // Pin every file of 7ec486affedcfbeb1af8f8ef53a3df0016e3cb50, independent of ZIP metadata.
    // Do not execute any historic code until both the full snapshot and its own inventory match.
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = $file->getPathname();
        $files[substr($path, strlen($target) + 1)] = hash_file('sha256', $path);
    }
    ksort($files, SORT_STRING);
    $hash = hash_init('sha256');
    foreach ($files as $name => $digest) hash_update($hash, $name."\0".$digest."\n");
    if (!hash_equals('b2791000d7a2df362e8e3ac67eb77f2516867c65ca82114eb42baba097c325a7', hash_final($hash))) {
        throw new RuntimeException('Das Upgrade-Testpaket stimmt nicht mit dem vollständigen Original 7ec486a überein.');
    }
    (new PackageStore($target.'/distribution'))->verify();
    return $target;
}
