<?php
/**
 * One-time: create the rules signing key pair.
 *
 *   php bin/bfg-keygen.php ~/.bfg-rules-signing.key
 *
 * Writes the SECRET key to the given path (mode 600). Keep it off GitHub,
 * back it up. Prints the PUBLIC key: put it in BFG_Updates::PUBKEY in
 * botfarm-gate.php for the next release.
 */

if ( PHP_SAPI !== 'cli' ) exit( 1 );
$path = $argv[1] ?? '';
if ( $path === '' ) {
    fwrite( STDERR, "Usage: php bin/bfg-keygen.php /path/to/secret.key\n" );
    exit( 1 );
}
if ( file_exists( $path ) ) {
    fwrite( STDERR, "Refusing to overwrite an existing key: $path\n" );
    exit( 1 );
}
$pair = sodium_crypto_sign_keypair();
$old  = umask( 077 );
file_put_contents( $path, base64_encode( sodium_crypto_sign_secretkey( $pair ) ) . "\n" );
umask( $old );
chmod( $path, 0600 );
echo "Secret key written to $path (keep it private, back it up).\n";
echo "Public key (BFG_Updates::PUBKEY):\n" . base64_encode( sodium_crypto_sign_publickey( $pair ) ) . "\n";
