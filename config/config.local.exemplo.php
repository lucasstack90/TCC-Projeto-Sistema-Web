<?php

/**
 * Copie este arquivo para config/config.local.php e preencha com os dados
 * reais deste computador. O config.local.php NÃO vai para o GitHub
 * (.gitignore) e substitui só os valores que ele trouxer.
 */

return [
    'app' => [
        // Endereço que as pessoas usam para abrir o sistema (vai no link do e-mail).
        'url' => 'http://localhost/TCC-Projeto-Sistema-Web',
    ],
    'email' => [
        'host'      => 'smtp.gmail.com',
        'porta'     => 587,
        'seguranca' => 'tls',
        'usuario'   => 'sua.conta@gmail.com',
        'senha'     => 'senha de app de 16 letras',
        'remetente' => 'sua.conta@gmail.com',
        'nome'      => 'PAWSAFE',
    ],
];
