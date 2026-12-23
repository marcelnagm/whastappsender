# Upgrade para o Laravel 12

Laravel 9.46 → 12.78, PHP mínimo 8.2. Verificado: suíte completa (1322 testes) com PHP 8.2, `composer audit` sem alertas, e a demo com MySQL.

## Publicar

1. Faça backup do banco e do diretório da aplicação.
2. Confirme PHP 8.2+ no servidor web, na fila e no cron (e na imagem Docker `meu-php`, se usada).
3. Publique o código e rode:

```bash
composer install --no-dev --optimize-autoloader
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
php artisan package:discover
php artisan migrate --force
php artisan optimize:clear
php artisan queue:restart
```

4. Teste no ambiente real: login, envio de campanha, importação de planilha, e-mail (IMAP), upload para o S3 e Redis, se usado. A suíte não cobre esses serviços reais.

Para voltar atrás: restaure o código anterior e rode `composer install` de novo.
