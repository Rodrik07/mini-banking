<?php
use Slim\Factory\AppFactory;

// Carica le dipendenze Composer
require __DIR__ . '/vendor/autoload.php';

// Carica il controller bancario
require __DIR__ . '/controllers/BankController.php';

// Crea l'app Slim
$app = AppFactory::create();

// Middleware per routing e gestione errori
$app->addRoutingMiddleware();
$app->addErrorMiddleware(true, true, true);

// ==========================================
// ROTTE API BANCA
// ==========================================

// Transazioni
$app->get('/accounts', \BankController::class . ':accounts'); // Lista conti  
$app->get('/accounts/{id}', \BankController::class . ':accountById');// Lista conto per ID
$app->get('/accounts/{id}/transactions', \BankController::class . ':listTransactions');// Lista transazioni
$app->get('/accounts/{id}/transactions/{transactionId}', \BankController::class . ':getTransaction'); // Dettagli transazione
$app->post('/accounts/{id}/deposits', \BankController::class . ':createDeposit');// Crea deposito
$app->post('/accounts/{id}/withdrawals', \BankController::class . ':createWithdrawal');// Crea prelievo
$app->put('/accounts/{id}/transactions/{transactionId}', \BankController::class . ':updateTransaction'); // Modifica descrizione
$app->delete('/accounts/{id}/transactions/{transactionId}', \BankController::class . ':deleteTransaction'); // Elimina transazione

// Saldo e conversioni
$app->get('/accounts/{id}/balance', \BankController::class . ':getBalance');// Saldo attuale
$app->get('/accounts/{id}/balance/convert/fiat', \BankController::class . ':convertFiat');// Converti in valuta fiat
$app->get('/accounts/{id}/balance/convert/crypto', \BankController::class . ':convertCrypto');// Converti in crypto

// Valute
$app->get('/currencies/fiat', \BankController::class . ':getFiatCurrencies');
$app->get('/currencies/crypto', \BankController::class . ':getCryptoCurrencies');

// Avvia l'applicazione
$app->run();
?>