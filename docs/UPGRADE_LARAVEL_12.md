# Upgrade para o Laravel 12 (branch `upgrade/laravel-12`)

**Atenção:** nesta branch o `composer.lock` ainda é o do Laravel 9. Não faça deploy dela antes de gerar o novo lock.
Nada aqui foi executado com o Laravel 12: as versões do `composer.json` ainda não foram resolvidas nem testadas.

Em uma cópia de desenvolvimento, com PHP 8.2 ou mais novo:

```bash
git checkout upgrade/laravel-12
composer update --with-all-dependencies
php artisan test
composer audit
```

Depois, faça commit do `composer.lock`. Se o `composer update` ou os testes falharem, guarde a saída completa para ajustar o código.

Antes de publicar: backup do banco, `php artisan migrate --force`, `php artisan optimize:clear` e um teste de login, envio de campanha, importação de planilha e e-mail (IMAP).
