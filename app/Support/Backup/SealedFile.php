<?php

namespace App\Support\Backup;

use RuntimeException;

/**
 * Fichier chiffré par blocs (XChaCha20-Poly1305), lisible seulement avec la clé secrète. Chaque fichier a sa propre clé,
 * elle-même fermée avec la clé publique : le serveur qui écrit une sauvegarde ne peut pas en relire une seule.
 *
 * Format : signature, clé fermée, en-tête du flux, puis des blocs de CHUNK octets ; le dernier porte une marque de fin, donc
 * un fichier coupé, modifié ou recomposé est refusé.
 */
final class SealedFile
{
    private const MAGIC = "NONKE1\n";

    private const CHUNK = 65536;

    private const SEALED_KEY = SODIUM_CRYPTO_BOX_SEALBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES;

    /** @return array{public: string, secret: string} en base64 */
    public static function newKeys(): array
    {
        $pair = sodium_crypto_box_keypair();

        return ['public' => base64_encode(sodium_crypto_box_publickey($pair)), 'secret' => base64_encode(sodium_crypto_box_secretkey($pair))];
    }

    public static function publicKeyFor(string $secret): string
    {
        return base64_encode(sodium_crypto_box_publickey_from_secretkey(self::key($secret)));
    }

    /**
     * @param  callable(callable(string): void): void  $produce  reçoit la fonction qui écrit un morceau en clair
     */
    public static function write(string $path, string $publicKey, callable $produce): void
    {
        $public = self::key($publicKey);
        $out = fopen($path, 'wb') ?: throw new RuntimeException("Écriture impossible : $path");
        $put = function (string $bytes) use ($out) {
            if (fwrite($out, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Écriture interrompue : disque plein ?');
            }
        };

        try {
            $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            $put(self::MAGIC.sodium_crypto_box_seal($key, $public).$header);

            $buffer = '';
            $produce(function (string $plain) use (&$buffer, &$state, $put) {
                $buffer .= $plain;
                // Le dernier bloc plein reste en attente : c'est peut-être lui qui portera la marque de fin.
                while (strlen($buffer) > self::CHUNK) {
                    $put(sodium_crypto_secretstream_xchacha20poly1305_push($state, substr($buffer, 0, self::CHUNK)));
                    $buffer = substr($buffer, self::CHUNK);
                }
            });
            $put(sodium_crypto_secretstream_xchacha20poly1305_push($state, $buffer, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL));
        } finally {
            fclose($out);
        }
    }

    /**
     * @param  resource  $in
     * @param  callable(string): void  $consume
     */
    public static function read($in, string $secretKey, callable $consume): void
    {
        $secret = self::key($secretKey);
        if (self::take($in, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new RuntimeException("Ce fichier n'est pas une sauvegarde Nonké.");
        }
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($secret, sodium_crypto_box_publickey_from_secretkey($secret));
        $key = sodium_crypto_box_seal_open(self::take($in, self::SEALED_KEY), $pair);
        if ($key === false) {
            throw new RuntimeException("La clé secrète n'ouvre pas cette sauvegarde.");
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(self::take($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key);

        do {
            $block = self::take($in, self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
            $result = strlen($block) < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES ? false
                : sodium_crypto_secretstream_xchacha20poly1305_pull($state, $block);
            if ($result === false) {
                throw new RuntimeException('Sauvegarde abîmée ou incomplète.');
            }
            $consume($result[0]);
        } while ($result[1] !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
    }

    /** Lit exactement $length octets, sauf en fin de fichier (un flux réseau rend souvent moins que demandé). */
    private static function take($in, int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length && ! feof($in)) {
            $part = fread($in, $length - strlen($bytes));
            if ($part === false) {
                break;
            }
            $bytes .= $part;
        }

        return $bytes;
    }

    private static function key(string $base64): string
    {
        $key = base64_decode(trim($base64), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new RuntimeException('Clé de sauvegarde invalide : elle fait 44 caractères et finit par « = ».');
        }

        return $key;
    }
}
