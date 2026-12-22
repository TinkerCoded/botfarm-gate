<?php
/**
 * Sign a release zip before uploading it to a GitHub release:
 *
 *   php bin/sign-release.php ~/.bfg-rules-signing.key /path/to/botfarm-gate-vX.Y.Z.zip
 *
 * Writes <zip>.vsig (signs version + SHA-256; checked by 1.0.5 and later)
 * and <zip>.sig (plain; checked by 1.0.4 and older). Attach the zip and BOTH
 * signature files to the release.
 */

if ( PHP_SAPI !== 'cli' ) exit( 1 );
$key_path = $argv[1] ?? '';
$zip      = $argv[2] ?? '';
if ( $key_path === '' || $zip === '' || ! is_readable( $key_path ) || ! is_readable( $zip ) ) {
    fwrite( STDERR, "Usage: php bin/sign-release.php /path/to/secret.key /path/to/botfarm-gate-vX.Y.Z.zip\n" );
    exit( 1 );
}
if ( ! preg_match( '/^botfarm-gate-v(\d+\.\d+\.\d+)\.zip$/', basename( $zip ), $zm ) ) {
    fwrite( STDERR, "The zip must be named botfarm-gate-vX.Y.Z.zip (that's the name installs look for).\n" );
    exit( 1 );
}
$secret = base64_decode( trim( file_get_contents( $key_path ) ), true );
if ( false === $secret || strlen( $secret ) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES ) {
    fwrite( STDERR, "That is not a BotFarm Gate secret key.\n" );
    exit( 1 );
}

// The zip's own botfarm-gate.php must carry the matching public key and the
// version in the file name, or installs would reject or mislabel it.
$za = new ZipArchive();
if ( true !== $za->open( $zip ) ) {
    fwrite( STDERR, "Cannot open the zip.\n" );
    exit( 1 );
}
$main = $za->getFromName( 'botfarm-gate/botfarm-gate.php' );
$upd  = $za->getFromName( 'botfarm-gate/includes/class-bfg-updates.php' );
$za->close();
if ( false === $main ) {
    fwrite( STDERR, "The zip must contain botfarm-gate/botfarm-gate.php (top folder named botfarm-gate).\n" );
    exit( 1 );
}
if ( ! preg_match( "/define\\( 'BFG_VERSION', '([^']+)' \\)/", $main, $vm ) || $vm[1] !== $zm[1] ) {
    fwrite( STDERR, "Version mismatch: file name says {$zm[1]}, plugin says " . ( $vm[1] ?? '?' ) . ".\n" );
    exit( 1 );
}
$derived = base64_encode( sodium_crypto_sign_publickey_from_secretkey( $secret ) );
if ( false === $upd || ! preg_match( "/const PUBKEY = '([^']*)';/", $upd, $pm ) || ! hash_equals( $derived, $pm[1] ) ) {
    fwrite( STDERR, "MISMATCH: the zip's public key (BFG_Updates::PUBKEY) does not belong to this secret key. Nothing was signed.\n" );
    exit( 1 );
}

$msg = "botfarm-gate release v{$zm[1]} sha256:" . hash_file( 'sha256', $zip );
file_put_contents( $zip . '.vsig', base64_encode( sodium_crypto_sign_detached( $msg, $secret ) ) . "\n" );
file_put_contents( $zip . '.sig', base64_encode( sodium_crypto_sign_detached( file_get_contents( $zip ), $secret ) ) . "\n" );
echo "Signed " . basename( $zip ) . " -> .vsig and .sig\nAttach the zip and both signature files to the GitHub release tagged v{$zm[1]}.\n";
