# Bundled libraries

Loaded only by `vendor/autoload.php`, which the SFTP transport (`includes/Source/class-sftp.php`) requires when it runs.

| Library | Version | Source (commit) | License | Folder |
|---|---|---|---|---|
| phpseclib/phpseclib | 3.0.59 (LTS branch, PHP 5.6–8.x; 4.x needs PHP 8.1) | `527959f6f26591d532c07cf1c426585ef7279fa9` | MIT (`phpseclib/LICENSE`) | `phpseclib/` = the package's `phpseclib/` folder, without `bootstrap.php` (only for PHP < 8) |
| paragonie/constant_time_encoding | 3.1.5 (needed by phpseclib) | `ceed38ba49d98b85808edfc4f04750ff61eb9739` | MIT (`paragonie-constant-time/LICENSE.txt`) | `paragonie-constant-time/` = the package's `src/` |

Pure PHP SSH2/SFTP: no system program, shell, exec or extension is needed. phpseclib uses OpenSSL, sodium, GMP or BCMath when the host has them (faster), and its own PHP code otherwise.

## Prefixed namespaces

Other WordPress plugins bundle phpseclib too, often another version. So that two copies never meet, every namespace is prefixed:

- `phpseclib3\` → `ConnectByCode\Vendor\phpseclib3\`
- `ParagonIE\ConstantTime\` → `ConnectByCode\Vendor\ParagonIE\ConstantTime\`

## Updating

1. Download the release zipballs of both packages (the commit from packagist.org).
2. Copy the folders as listed in the table.
3. Prefix the namespaces:

   ```sh
   find phpseclib paragonie-constant-time -name '*.php' -print0 | xargs -0 perl -pi -e '
     s/(?<![\w\\])(\\?)phpseclib3(?=\\|;)/$1ConnectByCode\\Vendor\\phpseclib3/g;
     s/(?<![\w\\])(\\?)ParagonIE\\ConstantTime(?=\\|;)/$1ConnectByCode\\Vendor\\ParagonIE\\ConstantTime/g;
     s/\\\\phpseclib3\\\\/\\\\ConnectByCode\\\\Vendor\\\\phpseclib3\\\\/g'
   ```

4. Check that `grep -rn phpseclib3 phpseclib | grep -v Vendor` finds nothing.
5. Run `tests/manual/korak-8-7-7-6.sh`.
