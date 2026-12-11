# realizza-group
## Integrazione Sidial

Nel database **Realizza di collaudo**, applicare `php artisan migrate`. Configurare nel file di ambiente i parametri `SIDIAL_DB_*` elencati in `.env.example`. Usare un account con soli privilegi SELECT, indicare in `SIDIAL_DB_SSL_CA` il percorso del bundle CA del server e in `SIDIAL_PORTAL_URL` l'URL HTTPS ufficiale. Il pulsante nella lista lead apre il portale in una scheda separata.

1. Per ciascun operatore verificare i due account e registrare il collegamento con `php artisan sidial:map ID_UTENTE_SIDIAL ID_UTENTE_REALIZZA`. Il comando richiede il permesso CRM di creare lead e rifiuta associazioni in conflitto.
2. Configurare una coda asincrona con worker attivo e una cache condivisa che supporti i lock. Lo scheduler Laravel deve ricevere `php artisan schedule:run` ogni minuto. Il timeout del worker deve essere inferiore al `retry_after` della connessione di coda.
3. Impostare `SIDIAL_ENABLED=true`, aggiornare la cache di configurazione se utilizzata e riavviare i worker. Il primo job inizializza `sidial_checkpoint` con ora e ID massimo della replica. Iniziare la chiamata di collaudo **dopo** la comparsa del checkpoint. Gli esiti registrati nello stesso secondo del checkpoint vengono esclusi per rispettare il limite sullo storico.
4. Registrare un esito manuale e verificare nella lista lead del collaboratore il contatto e il relativo stato. Monitorare nel CRM `sidial_events` (ID evento, tentativi e prossimo retry), `sidial_gaps` (intervalli ID mancanti) e l'avanzamento del checkpoint. Per sospendere impostare `SIDIAL_ENABLED=false`, aggiornare la configurazione e riavviare i worker. La riattivazione riprende dal checkpoint conservato.

Gli export del 9 dicembre 2026 riportano una chiave primaria incrementale sul log esiti, un indice sul lead nel CDR e un indice sullo username operatore. Il log esiti distingue `agent` dagli eventi del motore. Manca una chiave chiamata comune. La sincronizzazione richiede un solo CDR con stesso lead, operatore e stato finale registrato, entro i 15 minuti che precedono l'esito. Il campione contiene anche CDR con esito e durata zero. La correlazione va confermata con una chiamata controllata. Eventi ambigui o incompleti restano in attesa, con retry fino a un intervallo di 256 minuti.

Il campo univoco `customers.sidial_id` identifica provenienza e contatto. Gli aggiornamenti usano l'ultimo evento applicato e le impronte dei singoli valori importati. Vengono preservati i valori modificati nel CRM, inclusa un'assegnazione manuale. Un esito riconosciuto usa lo stato lead del CRM. Un esito sconosciuto mantiene lo stato corrente oppure inizializza un nuovo lead con lo stato ordinario “Nuovo”. Un conflitto di identità con un'anagrafica esistente resta in attesa di verifica. Il flusso crea l'anagrafica lead senza generare opportunità finanziarie prive di dati.

Il test `php vendor/bin/pest tests/Feature/SidialSyncTest.php` usa due database SQLite in memoria.
