# realizza-group
## Integrazione Sidial

Nel database **Realizza di collaudo**, applicare `php artisan migrate`. Configurare nel file di ambiente i parametri `SIDIAL_DB_*` elencati in `.env.example`. Usare un account con soli privilegi SELECT, indicare in `SIDIAL_DB_SSL_CA` il percorso del bundle CA del server e in `SIDIAL_PORTAL_URL` l'URL HTTPS ufficiale. Il pulsante nella lista lead apre il portale in una scheda separata.

1. Verificare che ogni operatore Sidial attivo abbia la stessa email di un utente CRM utilizzabile con permesso di creazione lead. Il confronto ignora maiuscole e spazi esterni e richiede un indirizzo valido e univoco in entrambi i sistemi. Le associazioni storiche in `sidial_operators` servono solo a rilevare conflitti (`mapping_conflict`). Dopo la correzione dei dati il sistema riprova automaticamente. Per gli eventi già in revisione usare `php artisan sidial:retry ID_EVENTO`.
2. Configurare una coda asincrona con worker attivo e una cache condivisa che supporti i lock. Lo scheduler Laravel deve ricevere `php artisan schedule:run` ogni minuto. Il timeout del worker deve essere inferiore al `retry_after` della connessione di coda.
3. Impostare `SIDIAL_ENABLED=true`, aggiornare la cache di configurazione se utilizzata e riavviare i worker. Il primo job inizializza `sidial_checkpoint` con ora e ID massimo della replica. Iniziare la chiamata di collaudo **dopo** la comparsa del checkpoint. Gli esiti registrati nello stesso secondo del checkpoint vengono esclusi per rispettare il limite sullo storico.
4. Registrare un esito manuale e verificare nella lista lead del collaboratore il contatto e il relativo stato. Monitorare nel CRM `sidial_events` (ID evento, tentativi e prossimo retry), `sidial_gaps` (intervalli ID mancanti) e l'avanzamento del checkpoint. Per sospendere impostare `SIDIAL_ENABLED=false`, aggiornare la configurazione e riavviare i worker. La riattivazione riprende dal checkpoint conservato.

Gli export del 9 dicembre 2026 riportano una chiave primaria incrementale sul log esiti, un indice sul lead nel CDR e un indice sullo username operatore. Il log esiti distingue `agent` dagli eventi del motore. Manca una chiave chiamata comune. La sincronizzazione richiede un solo CDR con stesso lead, operatore e stato finale registrato, entro i 15 minuti che precedono l'esito. Il campione contiene anche CDR con esito e durata zero. La correlazione va confermata con una chiamata controllata. Eventi ambigui o incompleti restano in attesa, con retry fino a un intervallo di 256 minuti.

Il campo univoco `customers.sidial_id` identifica provenienza e contatto. Gli aggiornamenti usano l'ultimo evento applicato e le impronte dei singoli valori importati. Vengono preservati i valori modificati nel CRM, inclusa un'assegnazione manuale. Un esito riconosciuto usa lo stato lead del CRM. Un esito sconosciuto mantiene lo stato corrente oppure inizializza un nuovo lead con lo stato ordinario “Nuovo”. Un conflitto di identità con un'anagrafica esistente resta in attesa di verifica. Il flusso crea l'anagrafica lead senza generare opportunità finanziarie prive di dati.

### Nominativi Sidial

`SidialNameNormalizer` compatta gli spazi e mantiene maiuscole, accenti e apostrofi. Se entrambi i campi sono valorizzati conserva l'ordine originale. Se è valorizzato solo `name` o solo `surname`, interpreta la prima parola come cognome, includendo la seconda in presenza di una particella iniziale riconosciuta. Il resto deve essere un nome singolo o una coppia presente in `COMPOUND_NAMES`. I confronti ignorano le maiuscole.

È una convenzione delle liste. Due parole possono anche indicare un cognome doppio o seguire l'ordine inverso. Una coppia nota da sola, una particella senza nome, iniziali isolate, separatori inattesi e sequenze non riconosciute restano irrisolti. Per esempio, con un cognome doppio senza trattino e un nome singolo la separazione viene sospesa, salvo coincidenze con un nome composto noto. Ampliare le liste solo con esempi verificati e test.

Se i campi sono separati, ciascuno deve contenere almeno una lettera e, dopo la pulizia degli spazi, nessun numero o carattere di controllo. Se l'unico valore ricevuto coincide con il nome o il cognome già presente nel CRM, viene trattato come dato parziale per evitare di dividere un cognome doppio o un nome composto.

Se la separazione fallisce, un nuovo lead resta in `missing_identity`. Per un lead esistente si conservano entrambi i campi CRM e si elaborano gli altri dati come di consueto. Una separazione riuscita passa dagli stessi controlli sulle modifiche manuali. Per i nominativi con più parole si verificano anche eventuali duplicati con lo stesso telefono e spazi interni diversi nel CRM. Nessun aggiornamento massivo dello storico.

### Recupero controllato

1. Dopo l'attivazione della correzione, identificare nel CRM gli eventi sospesi con una lettura mirata.

   ```sql
   SELECT event_id, attempts, retry_at
   FROM sidial_events
   WHERE reason = 'missing_identity' AND needs_review = 1
   ORDER BY event_id;
   ```

2. Verificare per ogni evento il formato attuale sulla replica e la disponibilità di un telefono valido. Anche un telefono assente o non valido causa `missing_identity`. Gli eventi con `needs_review = 0` riprovano automaticamente.
3. Iniziare con un solo ID verificato. Eseguire `php artisan sidial:retry ID_EVENTO` e attendere il ciclo ordinario. Il comando rende riprocessabile quel solo evento e azzera i suoi tentativi. Un eventuale `php artisan sidial:sync` elabora anche altri eventi dovuti e può avanzare il cursore. Non eseguire `sidial:activate` e non modificare il checkpoint.
4. Verificare l'uscita dalla coda e confrontare `customers.sidial_event_id` e audit con l'evento. Un evento superato può uscire senza scritture. Se rimane in coda, controllare il motivo prima di procedere con altri ID. Non forzare i conflitti di identità.

Eseguire `php vendor/bin/pest --filter=Sidial` per i test unitari e il collaudo con CRM e replica SQLite in memoria.
