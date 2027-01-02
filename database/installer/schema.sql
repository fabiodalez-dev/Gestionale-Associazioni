-- Gestione Associazioni — schema del database vuoto per l'installer web.
-- Generato da `php artisan installer:genera-schema` (server 9.6.0).
-- NON modificare a mano: rigenera il file dopo ogni nuova migration.
-- Formato: ogni istruzione termina con ";" a fine riga; i commenti iniziano con "--".

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `abilitazioni`;
CREATE TABLE `abilitazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `istruttore_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `conseguita_il` date NOT NULL,
  `scade_il` date DEFAULT NULL,
  `ente` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `registrata_da` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `promemoria` smallint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `abilitazioni_tipo_id_foreign` (`tipo_id`),
  KEY `abilitazioni_socio_id_foreign` (`socio_id`),
  KEY `abilitazioni_istruttore_id_foreign` (`istruttore_id`),
  KEY `abilitazioni_associazione_id_scade_il_index` (`associazione_id`,`scade_il`),
  CONSTRAINT `abilitazioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `abilitazioni_istruttore_id_foreign` FOREIGN KEY (`istruttore_id`) REFERENCES `istruttori` (`id`) ON DELETE CASCADE,
  CONSTRAINT `abilitazioni_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `abilitazioni_tipo_id_foreign` FOREIGN KEY (`tipo_id`) REFERENCES `tipi_abilitazione` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `accessi`;
CREATE TABLE `accessi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `guard` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `autenticabile_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `autenticabile_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email_tentata` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `esito` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `accessi_autenticabile_type_autenticabile_id_index` (`autenticabile_type`,`autenticabile_id`),
  KEY `idx_accessi_email_data` (`email_tentata`,`created_at`),
  KEY `idx_accessi_assoc_data` (`associazione_id`,`created_at`),
  KEY `accessi_associazione_id_index` (`associazione_id`),
  CONSTRAINT `accessi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `accounts`;
CREATE TABLE `accounts` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cognome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `telefono` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `preferenze` json DEFAULT NULL,
  `privacy_accettata_at` datetime DEFAULT NULL,
  `richiesta_socio_at` datetime DEFAULT NULL,
  `ultimo_accesso_at` datetime DEFAULT NULL,
  `remember_token` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `aspetto` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounts_associazione_id_email_unique` (`associazione_id`,`email`),
  UNIQUE KEY `accounts_socio_id_unique` (`socio_id`),
  KEY `accounts_associazione_id_index` (`associazione_id`),
  CONSTRAINT `accounts_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `accounts_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `activity_log`;
CREATE TABLE `activity_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `log_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `subject_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `subject_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `event` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `causer_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `causer_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attribute_changes` json DEFAULT NULL,
  `properties` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `subject` (`subject_type`,`subject_id`),
  KEY `causer` (`causer_type`,`causer_id`),
  KEY `activity_log_log_name_index` (`log_name`),
  KEY `activity_log_associazione_id_created_at_index` (`associazione_id`,`created_at`),
  CONSTRAINT `activity_log_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `addebiti_sepa`;
CREATE TABLE `addebiti_sepa` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `distinta_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mandato_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `quota_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `importo` decimal(12,2) NOT NULL,
  `descrizione` varchar(140) COLLATE utf8mb4_unicode_ci NOT NULL,
  `esito` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_corso',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `addebiti_sepa_associazione_id_foreign` (`associazione_id`),
  KEY `addebiti_sepa_distinta_id_foreign` (`distinta_id`),
  KEY `addebiti_sepa_mandato_id_foreign` (`mandato_id`),
  KEY `addebiti_sepa_quota_id_foreign` (`quota_id`),
  CONSTRAINT `addebiti_sepa_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `addebiti_sepa_distinta_id_foreign` FOREIGN KEY (`distinta_id`) REFERENCES `distinte_sepa` (`id`) ON DELETE CASCADE,
  CONSTRAINT `addebiti_sepa_mandato_id_foreign` FOREIGN KEY (`mandato_id`) REFERENCES `mandati_sepa` (`id`) ON DELETE CASCADE,
  CONSTRAINT `addebiti_sepa_quota_id_foreign` FOREIGN KEY (`quota_id`) REFERENCES `quote` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `adempimenti`;
CREATE TABLE `adempimenti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `manuale_pagina_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `mese_scadenza` tinyint unsigned NOT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_adempimenti_assoc_mese` (`associazione_id`,`mese_scadenza`),
  KEY `adempimenti_associazione_id_index` (`associazione_id`),
  KEY `adempimenti_manuale_pagina_id_foreign` (`manuale_pagina_id`),
  CONSTRAINT `adempimenti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `adempimenti_manuale_pagina_id_foreign` FOREIGN KEY (`manuale_pagina_id`) REFERENCES `manuale_pagine` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `adempimenti_anni`;
CREATE TABLE `adempimenti_anni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `adempimento_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno` smallint unsigned NOT NULL,
  `completato_at` datetime DEFAULT NULL,
  `completato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_adempimenti_anni_anno` (`adempimento_id`,`anno`),
  KEY `adempimenti_anni_completato_da_foreign` (`completato_da`),
  KEY `adempimenti_anni_associazione_id_index` (`associazione_id`),
  CONSTRAINT `adempimenti_anni_adempimento_id_foreign` FOREIGN KEY (`adempimento_id`) REFERENCES `adempimenti` (`id`) ON DELETE CASCADE,
  CONSTRAINT `adempimenti_anni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `adempimenti_anni_completato_da_foreign` FOREIGN KEY (`completato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `adesioni_proposta`;
CREATE TABLE `adesioni_proposta` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `proposta_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_adesioni_proposta_socio` (`proposta_id`,`socio_id`),
  KEY `adesioni_proposta_socio_id_foreign` (`socio_id`),
  KEY `adesioni_proposta_associazione_id_index` (`associazione_id`),
  CONSTRAINT `adesioni_proposta_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `adesioni_proposta_proposta_id_foreign` FOREIGN KEY (`proposta_id`) REFERENCES `proposte` (`id`) ON DELETE CASCADE,
  CONSTRAINT `adesioni_proposta_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `affiliazioni_sportive`;
CREATE TABLE `affiliazioni_sportive` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sigla` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice_affiliazione` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attiva` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `affiliazioni_sportive_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `affiliazioni_sportive_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `ambiti_plugin`;
CREATE TABLE `ambiti_plugin` (
  `plugin` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tag` json NOT NULL,
  `associazioni` json NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`plugin`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `annunci`;
CREATE TABLE `annunci` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'comunicazione',
  `corpo_html` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `data_assemblea` datetime DEFAULT NULL,
  `luogo_assemblea` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ordine_del_giorno` text COLLATE utf8mb4_unicode_ci,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `convocazione_inviata_at` timestamp NULL DEFAULT NULL,
  `pubblicato_dal` datetime DEFAULT NULL,
  `pubblicato_al` datetime DEFAULT NULL,
  `in_evidenza` tinyint(1) NOT NULL DEFAULT '0',
  `solo_soci` tinyint(1) NOT NULL DEFAULT '0',
  `creato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `telegram_inviato_at` timestamp NULL DEFAULT NULL,
  `webhook_inviato_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_annunci_pubblicazione` (`associazione_id`,`pubblicato_dal`,`pubblicato_al`),
  KEY `annunci_creato_da_foreign` (`creato_da`),
  KEY `annunci_associazione_id_index` (`associazione_id`),
  KEY `annunci_evento_id_foreign` (`evento_id`),
  CONSTRAINT `annunci_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `annunci_creato_da_foreign` FOREIGN KEY (`creato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `annunci_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `api_keys`;
CREATE TABLE `api_keys` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `globale` tinyint(1) NOT NULL DEFAULT '0',
  `api_key_hash` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `api_key_prefix` varchar(8) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `permessi` json NOT NULL,
  `attiva` tinyint(1) NOT NULL DEFAULT '1',
  `ultimo_utilizzo` datetime DEFAULT NULL,
  `scadenza` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `api_keys_api_key_hash_unique` (`api_key_hash`),
  KEY `api_keys_associazione_id_index` (`associazione_id`),
  CONSTRAINT `api_keys_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `appuntamenti`;
CREATE TABLE `appuntamenti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `da_tutore` tinyint(1) NOT NULL DEFAULT '0',
  `inizio` datetime NOT NULL,
  `fine` datetime NOT NULL,
  `motivo` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `disdetto_il` datetime DEFAULT NULL,
  `messaggio` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `promemoria_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `appuntamenti_sede_id_foreign` (`sede_id`),
  KEY `appuntamenti_socio_id_foreign` (`socio_id`),
  KEY `appuntamenti_account_id_foreign` (`account_id`),
  KEY `idx_appuntamenti_inizio` (`associazione_id`,`inizio`),
  CONSTRAINT `appuntamenti_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `appuntamenti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `appuntamenti_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `appuntamenti_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `articoli_materiale`;
CREATE TABLE `articoli_materiale` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `taglie` json DEFAULT NULL,
  `da_restituire` tinyint(1) NOT NULL DEFAULT '0',
  `archiviato` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `articoli_materiale_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `articoli_materiale_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `associazione_tag`;
CREATE TABLE `associazione_tag` (
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tag_associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`associazione_id`,`tag_associazione_id`),
  KEY `associazione_tag_tag_associazione_id_index` (`tag_associazione_id`),
  CONSTRAINT `associazione_tag_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `associazione_tag_tag_associazione_id_foreign` FOREIGN KEY (`tag_associazione_id`) REFERENCES `tag_associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `associazioni`;
CREATE TABLE `associazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `partita_iva` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `indirizzo` text COLLATE utf8mb4_unicode_ci,
  `citta` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `provincia` varchar(2) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cap` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `telefono` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `costo_tessera` decimal(10,2) DEFAULT NULL,
  `logo_url` text COLLATE utf8mb4_unicode_ci,
  `attiva` tinyint(1) NOT NULL DEFAULT '1',
  `frontend_pubblico_attivo` tinyint(1) NOT NULL DEFAULT '0',
  `iscrizioni_socio_aperte` tinyint(1) NOT NULL DEFAULT '1',
  `modalita_iscrizione` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'preiscrizione',
  `iscrizione_form_config` json DEFAULT NULL,
  `promemoria_rinnovo_config` json DEFAULT NULL,
  `auguri_automatici` tinyint(1) NOT NULL DEFAULT '0',
  `descrizione_pubblica` text COLLATE utf8mb4_unicode_ci,
  `tipo_scadenza_default` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'solare',
  `giorni_notifica_scadenza` int NOT NULL DEFAULT '30',
  `template_email_scadenza` text COLLATE utf8mb4_unicode_ci,
  `privacy_policy_html` longtext COLLATE utf8mb4_unicode_ci,
  `campi_obbligatori_config` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `associazioni_email_unique` (`email`),
  UNIQUE KEY `associazioni_partita_iva_unique` (`partita_iva`),
  UNIQUE KEY `associazioni_codice_fiscale_unique` (`codice_fiscale`),
  UNIQUE KEY `associazioni_slug_unique` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `attestati_partecipazione`;
CREATE TABLE `attestati_partecipazione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `corso_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `titolo` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ore` decimal(6,2) DEFAULT NULL,
  `testo` text COLLATE utf8mb4_unicode_ci,
  `firmatario` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ruolo_firmatario` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_dal` date NOT NULL,
  `data_al` date NOT NULL,
  `valido` tinyint(1) DEFAULT '1',
  `annullato_il` datetime DEFAULT NULL,
  `inviato_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_attestati_evento` (`evento_id`,`socio_id`,`valido`),
  UNIQUE KEY `uniq_attestati_corso` (`corso_id`,`socio_id`,`valido`),
  KEY `attestati_partecipazione_associazione_id_foreign` (`associazione_id`),
  KEY `attestati_partecipazione_socio_id_foreign` (`socio_id`),
  CONSTRAINT `attestati_partecipazione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `attestati_partecipazione_corso_id_foreign` FOREIGN KEY (`corso_id`) REFERENCES `corsi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `attestati_partecipazione_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `attestati_partecipazione_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `attivita_admin`;
CREATE TABLE `attivita_admin` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `scadenza` date DEFAULT NULL,
  `assegnatario_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `notabile_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `notabile_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'aperta',
  `completata_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `attivita_admin_notabile_type_notabile_id_index` (`notabile_type`,`notabile_id`),
  KEY `idx_attivita_assoc_stato_scadenza` (`associazione_id`,`stato`,`scadenza`),
  KEY `attivita_admin_associazione_id_index` (`associazione_id`),
  KEY `attivita_admin_assegnatario_id_index` (`assegnatario_id`),
  CONSTRAINT `attivita_admin_assegnatario_id_foreign` FOREIGN KEY (`assegnatario_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `attivita_admin_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `attrezzature`;
CREATE TABLE `attrezzature` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `codice_inventario` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `categoria` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `quantita` int unsigned NOT NULL DEFAULT '1',
  `valore_unitario` decimal(10,2) DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'buono',
  `spazio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ubicazione` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `mezzo` tinyint(1) NOT NULL DEFAULT '0',
  `targa` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `chilometri` int unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attrezzature_codice_inventario` (`associazione_id`,`codice_inventario`),
  KEY `attrezzature_spazio_id_foreign` (`spazio_id`),
  KEY `attrezzature_associazione_id_index` (`associazione_id`),
  KEY `idx_attrezzature_categoria` (`associazione_id`,`categoria`),
  CONSTRAINT `attrezzature_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `attrezzature_spazio_id_foreign` FOREIGN KEY (`spazio_id`) REFERENCES `spazi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `azioni_esterne`;
CREATE TABLE `azioni_esterne` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `icona` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `posizioni` json NOT NULL,
  `url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `segreto` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `azioni_esterne_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `azioni_esterne_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `azioni_esterne_chiamate`;
CREATE TABLE `azioni_esterne_chiamate` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `azione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `azione_nome` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `origine` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero_soci` smallint unsigned NOT NULL DEFAULT '0',
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_corso',
  `codice_http` smallint unsigned DEFAULT NULL,
  `errore` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gettone_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `gettone_scade_il` datetime NOT NULL,
  `gettone_usato_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `azioni_esterne_chiamate_gettone_hash_unique` (`gettone_hash`),
  KEY `azioni_esterne_chiamate_azione_id_foreign` (`azione_id`),
  KEY `azioni_esterne_chiamate_utente_id_foreign` (`utente_id`),
  KEY `azioni_esterne_chiamate_associazione_id_created_at_index` (`associazione_id`,`created_at`),
  CONSTRAINT `azioni_esterne_chiamate_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `azioni_esterne_chiamate_azione_id_foreign` FOREIGN KEY (`azione_id`) REFERENCES `azioni_esterne` (`id`) ON DELETE SET NULL,
  CONSTRAINT `azioni_esterne_chiamate_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `bandi`;
CREATE TABLE `bandi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ente` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `url` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'da_valutare',
  `scade_il` date DEFAULT NULL,
  `importo_richiesto` decimal(12,2) DEFAULT NULL,
  `importo_assegnato` decimal(12,2) DEFAULT NULL,
  `spese_dal` date DEFAULT NULL,
  `spese_al` date DEFAULT NULL,
  `rendiconto_entro` date DEFAULT NULL,
  `rendicontato_il` date DEFAULT NULL,
  `progetto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `voci` json DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `bandi_associazione_id_foreign` (`associazione_id`),
  KEY `bandi_progetto_id_foreign` (`progetto_id`),
  CONSTRAINT `bandi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `bandi_progetto_id_foreign` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `beneficiari`;
CREATE TABLE `beneficiari` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `codice` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'persona',
  `componenti` smallint unsigned NOT NULL DEFAULT '1',
  `dati` text COLLATE utf8mb4_unicode_ci,
  `informativa_il` date DEFAULT NULL,
  `token` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `chiuso_il` date DEFAULT NULL,
  `ridotto_il` datetime DEFAULT NULL,
  `registrato_da` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_beneficiari_codice` (`associazione_id`,`codice`),
  UNIQUE KEY `uniq_beneficiari_token` (`token`),
  CONSTRAINT `beneficiari_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `bilanci_sociali`;
CREATE TABLE `bilanci_sociali` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno` smallint unsigned NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'bozza',
  `dati` json DEFAULT NULL,
  `testi` json DEFAULT NULL,
  `immagini` json DEFAULT NULL,
  `verbale_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `documento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `generato_at` datetime DEFAULT NULL,
  `approvato_at` datetime DEFAULT NULL,
  `pubblicato_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bilanci_sociali_anno` (`associazione_id`,`anno`),
  KEY `bilanci_sociali_verbale_id_foreign` (`verbale_id`),
  KEY `bilanci_sociali_documento_id_foreign` (`documento_id`),
  KEY `bilanci_sociali_associazione_id_index` (`associazione_id`),
  CONSTRAINT `bilanci_sociali_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `bilanci_sociali_documento_id_foreign` FOREIGN KEY (`documento_id`) REFERENCES `documenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `bilanci_sociali_verbale_id_foreign` FOREIGN KEY (`verbale_id`) REFERENCES `verbali` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `bonifici`;
CREATE TABLE `bonifici` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `distinta_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `documento_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `documento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `beneficiario` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `iban` text COLLATE utf8mb4_unicode_ci,
  `importo` decimal(12,2) NOT NULL,
  `causale` varchar(140) COLLATE utf8mb4_unicode_ci NOT NULL,
  `esito` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_corso',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `bonifici_associazione_id_foreign` (`associazione_id`),
  KEY `bonifici_distinta_id_foreign` (`distinta_id`),
  KEY `bonifici_documento_type_documento_id_index` (`documento_type`,`documento_id`),
  CONSTRAINT `bonifici_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `bonifici_distinta_id_foreign` FOREIGN KEY (`distinta_id`) REFERENCES `distinte_bonifici` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `cache`;
CREATE TABLE `cache` (
  `key` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `expiration` bigint NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `cache_locks`;
CREATE TABLE `cache_locks` (
  `key` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `owner` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expiration` bigint NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_locks_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `calendario_feed_tokens`;
CREATE TABLE `calendario_feed_tokens` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `proprietario_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `proprietario_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `revoked_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `calendario_feed_tokens_token_hash_unique` (`token_hash`),
  KEY `calendario_feed_tokens_proprietario_type_proprietario_id_index` (`proprietario_type`,`proprietario_id`),
  KEY `calendario_feed_tokens_proprietario_idx` (`associazione_id`,`proprietario_type`,`proprietario_id`),
  CONSTRAINT `calendario_feed_tokens_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `campi_personalizzati`;
CREATE TABLE `campi_personalizzati` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome_campo` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_campo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `opzioni` text COLLATE utf8mb4_unicode_ci,
  `obbligatorio` tinyint(1) NOT NULL DEFAULT '0',
  `obbligatorio_preiscrizione` tinyint(1) NOT NULL DEFAULT '0',
  `ordine` int NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `campi_personalizzati_associazione_id_nome_campo_unique` (`associazione_id`,`nome_campo`),
  CONSTRAINT `campi_personalizzati_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `candidati_seduta`;
CREATE TABLE `candidati_seduta` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `seduta_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `richiesta_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `esito` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `motivo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo_socio` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `favorevoli` smallint unsigned DEFAULT NULL,
  `contrari` smallint unsigned DEFAULT NULL,
  `astenuti` smallint unsigned DEFAULT NULL,
  `conclusa_at` datetime DEFAULT NULL,
  `errore` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `conserva_scheda` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_candidati_seduta` (`seduta_id`,`richiesta_id`),
  KEY `candidati_seduta_associazione_id_foreign` (`associazione_id`),
  KEY `candidati_seduta_richiesta_id_foreign` (`richiesta_id`),
  CONSTRAINT `candidati_seduta_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `candidati_seduta_richiesta_id_foreign` FOREIGN KEY (`richiesta_id`) REFERENCES `richieste_iscrizione` (`id`) ON DELETE CASCADE,
  CONSTRAINT `candidati_seduta_seduta_id_foreign` FOREIGN KEY (`seduta_id`) REFERENCES `sedute_ammissione` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `candidature`;
CREATE TABLE `candidature` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `elezione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `presentazione` text COLLATE utf8mb4_unicode_ci,
  `lista` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `origine` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `accettata_at` datetime DEFAULT NULL,
  `ritirata_at` datetime DEFAULT NULL,
  `preferenze_sala` smallint unsigned NOT NULL DEFAULT '0',
  `preferenze_totali` smallint unsigned DEFAULT NULL,
  `posizione` smallint unsigned DEFAULT NULL,
  `eletta` tinyint(1) NOT NULL DEFAULT '0',
  `in_ballottaggio` tinyint(1) NOT NULL DEFAULT '0',
  `preferenze_sala_ballottaggio` smallint unsigned NOT NULL DEFAULT '0',
  `preferenze_ballottaggio` smallint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_candidature_elezione_socio` (`elezione_id`,`socio_id`),
  KEY `candidature_socio_id_foreign` (`socio_id`),
  KEY `candidature_associazione_id_index` (`associazione_id`),
  CONSTRAINT `candidature_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `candidature_elezione_id_foreign` FOREIGN KEY (`elezione_id`) REFERENCES `elezioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `candidature_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `candidature_volontari`;
CREATE TABLE `candidature_volontari` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mansione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `posizione` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cognome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_nascita` date NOT NULL,
  `tutore_nome` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tutore_telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tutore_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `messaggio` text COLLATE utf8mb4_unicode_ci,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'nuova',
  `note` text COLLATE utf8mb4_unicode_ci,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `decisa_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `candidature_volontari_mansione_id_foreign` (`mansione_id`),
  KEY `candidature_volontari_sede_id_foreign` (`sede_id`),
  KEY `candidature_volontari_socio_id_foreign` (`socio_id`),
  KEY `idx_candidature_vol_stato` (`associazione_id`,`stato`,`created_at`),
  KEY `idx_candidature_vol_email` (`associazione_id`,`email`),
  CONSTRAINT `candidature_volontari_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `candidature_volontari_mansione_id_foreign` FOREIGN KEY (`mansione_id`) REFERENCES `mansioni` (`id`) ON DELETE SET NULL,
  CONSTRAINT `candidature_volontari_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `candidature_volontari_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `cariche`;
CREATE TABLE `cariche` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ruolo` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `inizio` date NOT NULL,
  `fine` date DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cariche_assoc_fine` (`associazione_id`,`fine`),
  KEY `cariche_socio_id_index` (`socio_id`),
  KEY `cariche_associazione_id_index` (`associazione_id`),
  CONSTRAINT `cariche_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cariche_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `carnet`;
CREATE TABLE `carnet` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `piano_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `corso_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ingressi_totali` smallint unsigned NOT NULL,
  `ingressi_residui` smallint unsigned NOT NULL,
  `data_acquisto` date NOT NULL,
  `data_scadenza` date DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'attivo',
  `quota_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `carnet_associazione_id_stato_index` (`associazione_id`,`stato`),
  KEY `carnet_socio_id_stato_index` (`socio_id`,`stato`),
  KEY `carnet_piano_id_index` (`piano_id`),
  KEY `carnet_corso_id_index` (`corso_id`),
  KEY `carnet_quota_id_index` (`quota_id`),
  CONSTRAINT `carnet_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `carnet_corso_id_foreign` FOREIGN KEY (`corso_id`) REFERENCES `corsi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `carnet_piano_id_foreign` FOREIGN KEY (`piano_id`) REFERENCES `piani_abbonamento` (`id`) ON DELETE SET NULL,
  CONSTRAINT `carnet_quota_id_foreign` FOREIGN KEY (`quota_id`) REFERENCES `quote` (`id`) ON DELETE SET NULL,
  CONSTRAINT `carnet_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `carnet_movimenti`;
CREATE TABLE `carnet_movimenti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `carnet_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `quantita` smallint NOT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `presenza_sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `storno_di_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `chiave_scalo` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `registrato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nota` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `carnet_movimenti_storno_di_id_unique` (`storno_di_id`),
  UNIQUE KEY `carnet_movimenti_chiave_scalo_unique` (`chiave_scalo`),
  KEY `carnet_movimenti_associazione_id_index` (`associazione_id`),
  KEY `carnet_movimenti_carnet_id_index` (`carnet_id`),
  KEY `carnet_movimenti_evento_id_index` (`evento_id`),
  KEY `carnet_movimenti_presenza_sede_id_index` (`presenza_sede_id`),
  KEY `carnet_movimenti_registrato_da_index` (`registrato_da`),
  CONSTRAINT `carnet_movimenti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `carnet_movimenti_carnet_id_foreign` FOREIGN KEY (`carnet_id`) REFERENCES `carnet` (`id`) ON DELETE CASCADE,
  CONSTRAINT `carnet_movimenti_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `carnet_movimenti_presenza_sede_id_foreign` FOREIGN KEY (`presenza_sede_id`) REFERENCES `presenze_sede` (`id`) ON DELETE SET NULL,
  CONSTRAINT `carnet_movimenti_registrato_da_foreign` FOREIGN KEY (`registrato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `categorie_movimento`;
CREATE TABLE `categorie_movimento` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `natura` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'istituzionale',
  `aliquota_iva` decimal(5,2) DEFAULT NULL,
  `natura_iva` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `detraibilita_iva` tinyint unsigned NOT NULL DEFAULT '100',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `voce_rendiconto` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `natura_scelta` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_categorie_movimento_nome_tipo` (`associazione_id`,`nome`,`tipo`),
  KEY `categorie_movimento_associazione_id_index` (`associazione_id`),
  CONSTRAINT `categorie_movimento_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `categorie_socio`;
CREATE TABLE `categorie_socio` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `testo_tessera` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `categorie_socio_associazione_id_nome_unique` (`associazione_id`,`nome`),
  CONSTRAINT `categorie_socio_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `cessazioni`;
CREATE TABLE `cessazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` date NOT NULL,
  `motivo` text COLLATE utf8mb4_unicode_ci,
  `delibera_numero` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delibera_data` date DEFAULT NULL,
  `registrata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cessazioni_assoc_data` (`associazione_id`,`data`),
  KEY `cessazioni_socio_id_index` (`socio_id`),
  KEY `cessazioni_registrata_da_foreign` (`registrata_da`),
  KEY `cessazioni_associazione_id_index` (`associazione_id`),
  CONSTRAINT `cessazioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cessazioni_registrata_da_foreign` FOREIGN KEY (`registrata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `cessazioni_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `chiusure`;
CREATE TABLE `chiusure` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `descrizione` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dal` date NOT NULL,
  `al` date NOT NULL,
  `annuale` tinyint(1) NOT NULL DEFAULT '0',
  `sospesa` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `chiusure_sede_id_foreign` (`sede_id`),
  KEY `chiusure_associazione_id_dal_index` (`associazione_id`,`dal`),
  CONSTRAINT `chiusure_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chiusure_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `compensi_istruttori`;
CREATE TABLE `compensi_istruttori` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `istruttore_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `periodo_dal` date NOT NULL,
  `periodo_al` date NOT NULL,
  `ore_totali` decimal(7,2) NOT NULL DEFAULT '0.00',
  `importo_ore` decimal(10,2) NOT NULL DEFAULT '0.00',
  `base_percentuale` decimal(10,2) DEFAULT NULL,
  `importo_percentuale` decimal(10,2) NOT NULL DEFAULT '0.00',
  `importo_totale` decimal(10,2) NOT NULL DEFAULT '0.00',
  `data_pagamento` date DEFAULT NULL,
  `metodo` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `compensi_istruttori_associazione_id_data_pagamento_index` (`associazione_id`,`data_pagamento`),
  KEY `compensi_istruttori_istruttore_id_periodo_al_index` (`istruttore_id`,`periodo_al`),
  CONSTRAINT `compensi_istruttori_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `compensi_istruttori_istruttore_id_foreign` FOREIGN KEY (`istruttore_id`) REFERENCES `istruttori` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `comunicazioni_programmate`;
CREATE TABLE `comunicazioni_programmate` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `oggetto` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `corpo_html` text COLLATE utf8mb4_unicode_ci,
  `annunci_ids` json DEFAULT NULL,
  `recipient_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'all',
  `recipient_filter_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sedi_ids` json DEFAULT NULL,
  `invia_dal` datetime NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'programmata',
  `motivo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `batch_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `destinatari` int unsigned DEFAULT NULL,
  `accodata_il` datetime DEFAULT NULL,
  `creata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `comunicazioni_programmate_associazione_id_foreign` (`associazione_id`),
  KEY `comunicazioni_programmate_creata_da_foreign` (`creata_da`),
  KEY `idx_programmate_stato_data` (`stato`,`invia_dal`),
  CONSTRAINT `comunicazioni_programmate_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `comunicazioni_programmate_creata_da_foreign` FOREIGN KEY (`creata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `conflitti_riunione`;
CREATE TABLE `conflitti_riunione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `riunione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `punto_indice` smallint unsigned NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `motivazione` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_conflitti_riunione_punto_socio` (`riunione_id`,`punto_indice`,`socio_id`),
  KEY `conflitti_riunione_socio_id_foreign` (`socio_id`),
  KEY `conflitti_riunione_associazione_id_index` (`associazione_id`),
  CONSTRAINT `conflitti_riunione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `conflitti_riunione_riunione_id_foreign` FOREIGN KEY (`riunione_id`) REFERENCES `riunioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `conflitti_riunione_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `consegne_materiale`;
CREATE TABLE `consegne_materiale` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `articolo_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `taglia` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `quantita` smallint unsigned NOT NULL DEFAULT '1',
  `consegnato_il` date DEFAULT NULL,
  `reso_il` date DEFAULT NULL,
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `consegne_materiale_associazione_id_foreign` (`associazione_id`),
  KEY `consegne_materiale_socio_id_foreign` (`socio_id`),
  KEY `consegne_materiale_articolo_id_taglia_index` (`articolo_id`,`taglia`),
  CONSTRAINT `consegne_materiale_articolo_id_foreign` FOREIGN KEY (`articolo_id`) REFERENCES `articoli_materiale` (`id`) ON DELETE CASCADE,
  CONSTRAINT `consegne_materiale_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `consegne_materiale_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `consensi`;
CREATE TABLE `consensi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `chiave` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `testo` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `accettato` tinyint(1) NOT NULL,
  `origine` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `documento_nome` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `documento_impronta` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `consensi_associazione_id_index` (`associazione_id`),
  KEY `consensi_socio_id_index` (`socio_id`),
  CONSTRAINT `consensi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `consensi_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `contatti_esterni`;
CREATE TABLE `contatti_esterni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'altro',
  `nome` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `referente` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `partita_iva` varchar(28) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `indirizzo` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cap` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `comune` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `provincia` varchar(2) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nazione` varchar(2) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'IT',
  `codice_destinatario` varchar(7) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pec` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `iban` varchar(34) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `tag` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_contatti_esterni_assoc_tipo` (`associazione_id`,`tipo`),
  KEY `contatti_esterni_associazione_id_index` (`associazione_id`),
  CONSTRAINT `contatti_esterni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `conte_cassa`;
CREATE TABLE `conte_cassa` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `conto_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` date NOT NULL,
  `contato` decimal(12,2) NOT NULL,
  `atteso` decimal(12,2) NOT NULL,
  `nota` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `registrata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `conte_cassa_associazione_id_foreign` (`associazione_id`),
  KEY `conte_cassa_conto_id_foreign` (`conto_id`),
  KEY `conte_cassa_registrata_da_foreign` (`registrata_da`),
  CONSTRAINT `conte_cassa_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `conte_cassa_conto_id_foreign` FOREIGN KEY (`conto_id`) REFERENCES `conti` (`id`) ON DELETE CASCADE,
  CONSTRAINT `conte_cassa_registrata_da_foreign` FOREIGN KEY (`registrata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `conti`;
CREATE TABLE `conti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `iban` varchar(34) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `metodi` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `saldo_iniziale` decimal(12,2) NOT NULL DEFAULT '0.00',
  `saldo_dal` date NOT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `conti_associazione_id_foreign` (`associazione_id`),
  KEY `conti_sede_id_foreign` (`sede_id`),
  CONSTRAINT `conti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `conti_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `contributi_cinque_per_mille`;
CREATE TABLE `contributi_cinque_per_mille` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno_finanziario` smallint unsigned NOT NULL,
  `importo` decimal(12,2) NOT NULL,
  `data_percezione` date NOT NULL,
  `spese_dal` date DEFAULT NULL,
  `accantonamento` decimal(12,2) NOT NULL DEFAULT '0.00',
  `delibera` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `finalita_accantonamento` text COLLATE utf8mb4_unicode_ci,
  `relazione` text COLLATE utf8mb4_unicode_ci,
  `redatto_il` date DEFAULT NULL,
  `trasmesso_il` date DEFAULT NULL,
  `pubblicato_il` date DEFAULT NULL,
  `comunicato_il` date DEFAULT NULL,
  `accantonamento_rendicontato_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cinque_per_mille_anno` (`associazione_id`,`anno_finanziario`),
  CONSTRAINT `contributi_cinque_per_mille_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `controlli_attrezzatura`;
CREATE TABLE `controlli_attrezzatura` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attrezzatura_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ogni_mesi` smallint unsigned DEFAULT NULL,
  `prossima_data` date DEFAULT NULL,
  `fornitore` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `costo_previsto` decimal(10,2) DEFAULT NULL,
  `promemoria_giorni` smallint unsigned DEFAULT NULL,
  `promemoria_inviato_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `controlli_attrezzatura_attrezzatura_id_foreign` (`attrezzatura_id`),
  KEY `controlli_attrezzatura_associazione_id_prossima_data_index` (`associazione_id`,`prossima_data`),
  CONSTRAINT `controlli_attrezzatura_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `controlli_attrezzatura_attrezzatura_id_foreign` FOREIGN KEY (`attrezzatura_id`) REFERENCES `attrezzature` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `convenzioni`;
CREATE TABLE `convenzioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `vantaggio` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `indirizzo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contatto` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sito` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dal` date DEFAULT NULL,
  `al` date DEFAULT NULL,
  `sul_sito` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `convenzioni_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `convenzioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `convocati`;
CREATE TABLE `convocati` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `convocazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_attesa',
  `motivo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `risposto_da` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `risposto_il` timestamp NULL DEFAULT NULL,
  `promemoria_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `convocati_convocazione_id_socio_id_unique` (`convocazione_id`,`socio_id`),
  KEY `convocati_associazione_id_foreign` (`associazione_id`),
  KEY `convocati_socio_id_foreign` (`socio_id`),
  CONSTRAINT `convocati_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `convocati_convocazione_id_foreign` FOREIGN KEY (`convocazione_id`) REFERENCES `convocazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `convocati_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `convocazioni`;
CREATE TABLE `convocazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `squadra_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `luogo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ritrovo` datetime DEFAULT NULL,
  `inizio` datetime NOT NULL,
  `rispondi_entro` date NOT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `annullata` tinyint(1) NOT NULL DEFAULT '0',
  `risultato` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `creata_da` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `convocazioni_associazione_id_foreign` (`associazione_id`),
  KEY `convocazioni_squadra_id_inizio_index` (`squadra_id`,`inizio`),
  CONSTRAINT `convocazioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `convocazioni_squadra_id_foreign` FOREIGN KEY (`squadra_id`) REFERENCES `squadre` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `corsi`;
CREATE TABLE `corsi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'corso',
  `disciplina` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stagione` int DEFAULT NULL,
  `data_inizio` date DEFAULT NULL,
  `data_fine` date DEFAULT NULL,
  `capienza` int unsigned DEFAULT NULL,
  `eta_min` tinyint unsigned DEFAULT NULL,
  `eta_max` tinyint unsigned DEFAULT NULL,
  `certificato_richiesto` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'nessuno',
  `natura` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'istituzionale',
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'bozza',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `sul_sito` tinyint(1) NOT NULL DEFAULT '0',
  `iscrizioni_online` tinyint(1) NOT NULL DEFAULT '0',
  `iscrizioni_dal` date DEFAULT NULL,
  `iscrizioni_al` date DEFAULT NULL,
  `iscrizioni_approvazione` tinyint(1) NOT NULL DEFAULT '1',
  `iscrizioni_giorni_pagamento` tinyint unsigned DEFAULT NULL,
  `attestato` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `corsi_associazione_id_stato_index` (`associazione_id`,`stato`),
  KEY `corsi_associazione_id_stagione_index` (`associazione_id`,`stagione`),
  KEY `corsi_sede_id_index` (`sede_id`),
  CONSTRAINT `corsi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `corsi_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `corso_istruttore`;
CREATE TABLE `corso_istruttore` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `corso_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `istruttore_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tariffa_oraria` decimal(8,2) DEFAULT NULL,
  `percentuale` decimal(5,2) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `corso_istruttore_corso_id_istruttore_id_unique` (`corso_id`,`istruttore_id`),
  KEY `corso_istruttore_associazione_id_index` (`associazione_id`),
  KEY `corso_istruttore_istruttore_id_index` (`istruttore_id`),
  CONSTRAINT `corso_istruttore_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `corso_istruttore_corso_id_foreign` FOREIGN KEY (`corso_id`) REFERENCES `corsi` (`id`) ON DELETE CASCADE,
  CONSTRAINT `corso_istruttore_istruttore_id_foreign` FOREIGN KEY (`istruttore_id`) REFERENCES `istruttori` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `corso_requisiti`;
CREATE TABLE `corso_requisiti` (
  `corso_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`corso_id`,`tipo_id`),
  KEY `corso_requisiti_tipo_id_foreign` (`tipo_id`),
  CONSTRAINT `corso_requisiti_corso_id_foreign` FOREIGN KEY (`corso_id`) REFERENCES `corsi` (`id`) ON DELETE CASCADE,
  CONSTRAINT `corso_requisiti_tipo_id_foreign` FOREIGN KEY (`tipo_id`) REFERENCES `tipi_abilitazione` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `crm_opportunita`;
CREATE TABLE `crm_opportunita` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `pipeline` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fase` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `posizione` int unsigned NOT NULL DEFAULT '0',
  `titolo` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `origine` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `valore` decimal(10,2) DEFAULT NULL,
  `prossima_azione_il` date DEFAULT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `responsabile_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contatto_esterno_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `esito` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `chiusa_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `crm_opp_colonna_idx` (`associazione_id`,`pipeline`,`fase`,`posizione`),
  KEY `crm_opportunita_responsabile_id_foreign` (`responsabile_id`),
  KEY `crm_opportunita_socio_id_foreign` (`socio_id`),
  KEY `crm_opportunita_contatto_esterno_id_foreign` (`contatto_esterno_id`),
  KEY `crm_opportunita_associazione_id_index` (`associazione_id`),
  CONSTRAINT `crm_opportunita_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `crm_opportunita_contatto_esterno_id_foreign` FOREIGN KEY (`contatto_esterno_id`) REFERENCES `contatti_esterni` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_opportunita_responsabile_id_foreign` FOREIGN KEY (`responsabile_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_opportunita_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `deleghe_riunione`;
CREATE TABLE `deleghe_riunione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `riunione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `delegante_socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `delegato_socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `origine` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `registrata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_deleghe_riunione_delegante` (`riunione_id`,`delegante_socio_id`),
  KEY `idx_deleghe_riunione_delegato` (`riunione_id`,`delegato_socio_id`),
  KEY `deleghe_riunione_delegante_socio_id_foreign` (`delegante_socio_id`),
  KEY `deleghe_riunione_delegato_socio_id_foreign` (`delegato_socio_id`),
  KEY `deleghe_riunione_registrata_da_foreign` (`registrata_da`),
  KEY `deleghe_riunione_associazione_id_index` (`associazione_id`),
  CONSTRAINT `deleghe_riunione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `deleghe_riunione_delegante_socio_id_foreign` FOREIGN KEY (`delegante_socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `deleghe_riunione_delegato_socio_id_foreign` FOREIGN KEY (`delegato_socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `deleghe_riunione_registrata_da_foreign` FOREIGN KEY (`registrata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `deleghe_riunione_riunione_id_foreign` FOREIGN KEY (`riunione_id`) REFERENCES `riunioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `dichiarazioni_interessi`;
CREATE TABLE `dichiarazioni_interessi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno` smallint unsigned NOT NULL,
  `nessun_conflitto` tinyint(1) NOT NULL DEFAULT '0',
  `interessi` text COLLATE utf8mb4_unicode_ci,
  `dichiarata_at` datetime NOT NULL,
  `registrata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_dichiarazioni_interessi_socio_anno` (`socio_id`,`anno`),
  KEY `dichiarazioni_interessi_registrata_da_foreign` (`registrata_da`),
  KEY `dichiarazioni_interessi_associazione_id_index` (`associazione_id`),
  CONSTRAINT `dichiarazioni_interessi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `dichiarazioni_interessi_registrata_da_foreign` FOREIGN KEY (`registrata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `dichiarazioni_interessi_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `discussioni`;
CREATE TABLE `discussioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `spazio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fissata` tinyint(1) NOT NULL DEFAULT '0',
  `chiusa` tinyint(1) NOT NULL DEFAULT '0',
  `ultima_attivita_at` datetime NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_discussioni_spazio_attivita` (`spazio_id`,`fissata`,`ultima_attivita_at`),
  KEY `discussioni_socio_id_foreign` (`socio_id`),
  KEY `discussioni_associazione_id_index` (`associazione_id`),
  CONSTRAINT `discussioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `discussioni_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `discussioni_spazio_id_foreign` FOREIGN KEY (`spazio_id`) REFERENCES `discussioni_spazi` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `discussioni_iscrizioni`;
CREATE TABLE `discussioni_iscrizioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `discussione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ultimo_riepilogo_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_discussioni_iscrizioni_socio` (`discussione_id`,`socio_id`),
  KEY `discussioni_iscrizioni_socio_id_foreign` (`socio_id`),
  KEY `discussioni_iscrizioni_associazione_id_index` (`associazione_id`),
  CONSTRAINT `discussioni_iscrizioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `discussioni_iscrizioni_discussione_id_foreign` FOREIGN KEY (`discussione_id`) REFERENCES `discussioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `discussioni_iscrizioni_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `discussioni_messaggi`;
CREATE TABLE `discussioni_messaggi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `discussione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `testo` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `allegati` json DEFAULT NULL,
  `nascosto_at` datetime DEFAULT NULL,
  `nascosto_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_discussioni_messaggi_discussione` (`discussione_id`,`created_at`),
  KEY `discussioni_messaggi_socio_id_foreign` (`socio_id`),
  KEY `discussioni_messaggi_nascosto_da_foreign` (`nascosto_da`),
  KEY `discussioni_messaggi_associazione_id_index` (`associazione_id`),
  CONSTRAINT `discussioni_messaggi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `discussioni_messaggi_discussione_id_foreign` FOREIGN KEY (`discussione_id`) REFERENCES `discussioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `discussioni_messaggi_nascosto_da_foreign` FOREIGN KEY (`nascosto_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `discussioni_messaggi_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `discussioni_profili`;
CREATE TABLE `discussioni_profili` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `regolamento_accettato_at` datetime DEFAULT NULL,
  `sospeso_at` datetime DEFAULT NULL,
  `sospeso_motivo` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `discussioni_profili_socio_id_unique` (`socio_id`),
  KEY `discussioni_profili_associazione_id_index` (`associazione_id`),
  CONSTRAINT `discussioni_profili_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `discussioni_profili_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `discussioni_segnalazioni`;
CREATE TABLE `discussioni_segnalazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `messaggio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `motivo` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gestita_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_discussioni_segnalazioni_socio` (`messaggio_id`,`socio_id`),
  KEY `discussioni_segnalazioni_socio_id_foreign` (`socio_id`),
  KEY `discussioni_segnalazioni_associazione_id_index` (`associazione_id`),
  CONSTRAINT `discussioni_segnalazioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `discussioni_segnalazioni_messaggio_id_foreign` FOREIGN KEY (`messaggio_id`) REFERENCES `discussioni_messaggi` (`id`) ON DELETE CASCADE,
  CONSTRAINT `discussioni_segnalazioni_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `discussioni_spazi`;
CREATE TABLE `discussioni_spazi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `accesso` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'tutti',
  `tag_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gruppo_dinamico_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ordine` smallint unsigned NOT NULL DEFAULT '0',
  `archiviato` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `discussioni_spazi_tag_id_foreign` (`tag_id`),
  KEY `discussioni_spazi_associazione_id_index` (`associazione_id`),
  KEY `discussioni_spazi_gruppo_dinamico_id_foreign` (`gruppo_dinamico_id`),
  CONSTRAINT `discussioni_spazi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `discussioni_spazi_gruppo_dinamico_id_foreign` FOREIGN KEY (`gruppo_dinamico_id`) REFERENCES `gruppi_dinamici` (`id`) ON DELETE SET NULL,
  CONSTRAINT `discussioni_spazi_tag_id_foreign` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `distinte_bonifici`;
CREATE TABLE `distinte_bonifici` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `conto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `iban` varchar(34) COLLATE utf8mb4_unicode_ci NOT NULL,
  `esecuzione_il` date NOT NULL,
  `messaggio` varchar(35) COLLATE utf8mb4_unicode_ci NOT NULL,
  `totale` decimal(12,2) NOT NULL,
  `eseguita_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `distinte_bonifici_associazione_id_foreign` (`associazione_id`),
  KEY `distinte_bonifici_conto_id_foreign` (`conto_id`),
  CONSTRAINT `distinte_bonifici_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `distinte_bonifici_conto_id_foreign` FOREIGN KEY (`conto_id`) REFERENCES `conti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `distinte_sepa`;
CREATE TABLE `distinte_sepa` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `addebito_il` date NOT NULL,
  `messaggio` varchar(35) COLLATE utf8mb4_unicode_ci NOT NULL,
  `totale` decimal(12,2) NOT NULL,
  `esito_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `distinte_sepa_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `distinte_sepa_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `documenti`;
CREATE TABLE `documenti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome_file` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `percorso_file` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `categoria` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pubblico` tinyint(1) NOT NULL DEFAULT '0',
  `categoria_pubblica` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dimensione_kb` int DEFAULT NULL,
  `caricato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `visibile_ai_soci` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `documenti_associazione_id_index` (`associazione_id`),
  KEY `documenti_caricato_da_index` (`caricato_da`),
  KEY `idx_documenti_assoc_created` (`associazione_id`,`created_at`),
  CONSTRAINT `documenti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `documenti_caricato_da_foreign` FOREIGN KEY (`caricato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `documenti_safeguarding`;
CREATE TABLE `documenti_safeguarding` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `adottato_il` date NOT NULL,
  `rivedere_entro` date DEFAULT NULL,
  `pubblicato_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `documenti_safeguarding_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `documenti_safeguarding_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `documenti_socio`;
CREATE TABLE `documenti_socio` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome_file` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `percorso_file` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `tipo_documento` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sottotipo` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_rilascio` date DEFAULT NULL,
  `data_scadenza` date DEFAULT NULL,
  `caricato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `verificato_at` datetime DEFAULT NULL,
  `verificato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `documenti_socio_socio_id_index` (`socio_id`),
  KEY `documenti_socio_associazione_id_index` (`associazione_id`),
  KEY `documenti_socio_caricato_da_index` (`caricato_da`),
  KEY `idx_documenti_socio_tipo_scadenza` (`associazione_id`,`tipo_documento`,`data_scadenza`),
  KEY `documenti_socio_verificato_da_index` (`verificato_da`),
  CONSTRAINT `documenti_socio_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `documenti_socio_caricato_da_foreign` FOREIGN KEY (`caricato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `documenti_socio_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `documenti_socio_verificato_da_foreign` FOREIGN KEY (`verificato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `documenti_verificabili`;
CREATE TABLE `documenti_verificabili` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `origine_type` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `origine_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nominativo_abbreviato` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `riferimento` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_documento` date DEFAULT NULL,
  `importo` decimal(10,2) DEFAULT NULL,
  `ore` decimal(8,2) DEFAULT NULL,
  `annullato_at` datetime DEFAULT NULL,
  `chiave_valida` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `impronta` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `documenti_verificabili_codice_unique` (`codice`),
  UNIQUE KEY `documenti_verificabili_chiave_valida_unique` (`chiave_valida`),
  KEY `documenti_verificabili_origine_type_origine_id_index` (`origine_type`,`origine_id`),
  KEY `documenti_verificabili_associazione_id_tipo_index` (`associazione_id`,`tipo`),
  CONSTRAINT `documenti_verificabili_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `donazioni`;
CREATE TABLE `donazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `donatore_nome` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `donatore_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `importo` decimal(10,2) NOT NULL,
  `anonimo` tinyint(1) NOT NULL DEFAULT '0',
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_attesa',
  `gateway` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transaction_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pagata_at` datetime DEFAULT NULL,
  `donatore_codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_precompilata` tinyint(1) NOT NULL DEFAULT '0',
  `rimborsata_il` date DEFAULT NULL,
  `ricorrenza_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `raccolta_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_donazioni_assoc_stato` (`associazione_id`,`stato`),
  KEY `idx_donazioni_assoc_pagata` (`associazione_id`,`pagata_at`),
  KEY `donazioni_associazione_id_index` (`associazione_id`),
  KEY `donazioni_ricorrenza_id_foreign` (`ricorrenza_id`),
  KEY `donazioni_raccolta_id_foreign` (`raccolta_id`),
  CONSTRAINT `donazioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `donazioni_raccolta_id_foreign` FOREIGN KEY (`raccolta_id`) REFERENCES `raccolte_fondi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `donazioni_ricorrenza_id_foreign` FOREIGN KEY (`ricorrenza_id`) REFERENCES `donazioni_ricorrenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `donazioni_ricorrenti`;
CREATE TABLE `donazioni_ricorrenti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `donatore_nome` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `donatore_email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `donatore_codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `importo` decimal(10,2) NOT NULL,
  `frequenza` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'month',
  `anonimo` tinyint(1) NOT NULL DEFAULT '0',
  `no_precompilata` tinyint(1) NOT NULL DEFAULT '0',
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_attesa',
  `stripe_subscription_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `terminata_il` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `donazioni_ricorrenti_associazione_id_stato_index` (`associazione_id`,`stato`),
  CONSTRAINT `donazioni_ricorrenti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `elenchi_trasparenza`;
CREATE TABLE `elenchi_trasparenza` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno` smallint unsigned NOT NULL,
  `pubblicato_il` timestamp NULL DEFAULT NULL,
  `pubblicato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `indirizzo_esterno` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `elenchi_trasparenza_associazione_id_tipo_anno_unique` (`associazione_id`,`tipo`,`anno`),
  KEY `elenchi_trasparenza_pubblicato_da_foreign` (`pubblicato_da`),
  CONSTRAINT `elenchi_trasparenza_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `elenchi_trasparenza_pubblicato_da_foreign` FOREIGN KEY (`pubblicato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `elezioni`;
CREATE TABLE `elezioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `riunione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `organo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `posti` tinyint unsigned NOT NULL,
  `max_preferenze` tinyint unsigned NOT NULL,
  `durata_mandato_mesi` smallint unsigned NOT NULL DEFAULT '36',
  `candidature_dal` date NOT NULL,
  `candidature_al` date NOT NULL,
  `anzianita_minima_mesi` smallint unsigned NOT NULL DEFAULT '0',
  `regola_parita` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'anzianita_iscrizione',
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'candidature',
  `turno` tinyint unsigned NOT NULL DEFAULT '1',
  `posti_ballottaggio` tinyint unsigned DEFAULT NULL,
  `voto_aperto_at` datetime DEFAULT NULL,
  `voto_chiuso_at` datetime DEFAULT NULL,
  `schede_valide_sala` smallint unsigned NOT NULL DEFAULT '0',
  `schede_bianche_sala` smallint unsigned NOT NULL DEFAULT '0',
  `schede_nulle_sala` smallint unsigned NOT NULL DEFAULT '0',
  `ballottaggio_schede_valide_sala` smallint unsigned NOT NULL DEFAULT '0',
  `ballottaggio_schede_bianche_sala` smallint unsigned NOT NULL DEFAULT '0',
  `ballottaggio_schede_nulle_sala` smallint unsigned NOT NULL DEFAULT '0',
  `proclamata_at` datetime DEFAULT NULL,
  `cariche_confermate_at` datetime DEFAULT NULL,
  `candidature_avvisate_at` datetime DEFAULT NULL,
  `risultato_avvisato_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `elezioni_riunione_id_foreign` (`riunione_id`),
  KEY `elezioni_associazione_id_index` (`associazione_id`),
  CONSTRAINT `elezioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `elezioni_riunione_id_foreign` FOREIGN KEY (`riunione_id`) REFERENCES `riunioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `email_log`;
CREATE TABLE `email_log` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `batch_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `queue_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `to_email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `to_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT '',
  `subject` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `template_codice` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `body_html` text COLLATE utf8mb4_unicode_ci,
  `status` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `error_message` text COLLATE utf8mb4_unicode_ci,
  `sent_by` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sent_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `email_log_associazione_id_index` (`associazione_id`),
  KEY `email_log_batch_id_index` (`batch_id`),
  KEY `email_log_socio_id_index` (`socio_id`),
  KEY `email_log_sent_by_index` (`sent_by`),
  KEY `email_log_sent_at_index` (`sent_at`),
  CONSTRAINT `email_log_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_log_sent_by_foreign` FOREIGN KEY (`sent_by`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `email_log_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `email_log_conteggi`;
CREATE TABLE `email_log_conteggi` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mese` char(7) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `totale` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_email_log_conteggi` (`associazione_id`,`mese`,`status`),
  CONSTRAINT `email_log_conteggi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `email_queue`;
CREATE TABLE `email_queue` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `batch_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tessera_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `to_email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `to_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT '',
  `subject` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `body_html` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `template_codice` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `priority` tinyint NOT NULL DEFAULT '5',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `attempts` int NOT NULL DEFAULT '0',
  `max_attempts` int NOT NULL DEFAULT '3',
  `last_attempt_at` datetime DEFAULT NULL,
  `next_attempt_at` datetime DEFAULT NULL,
  `error_message` text COLLATE utf8mb4_unicode_ci,
  `sent_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_eq_status` (`status`,`created_at`),
  KEY `email_queue_associazione_id_index` (`associazione_id`),
  KEY `email_queue_batch_id_index` (`batch_id`),
  KEY `email_queue_socio_id_index` (`socio_id`),
  KEY `email_queue_tessera_id_foreign` (`tessera_id`),
  CONSTRAINT `email_queue_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_queue_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL,
  CONSTRAINT `email_queue_tessera_id_foreign` FOREIGN KEY (`tessera_id`) REFERENCES `tessere` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `email_templates`;
CREATE TABLE `email_templates` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `codice` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `oggetto` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `corpo_html` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `corpo_json` text COLLATE utf8mb4_unicode_ci,
  `default_hash` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `traduzioni` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_template` (`associazione_id`,`codice`),
  KEY `email_templates_associazione_id_index` (`associazione_id`),
  CONSTRAINT `email_templates_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `esecuzioni_backup`;
CREATE TABLE `esecuzioni_backup` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL,
  `file` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `errore` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `iniziato_il` datetime DEFAULT NULL,
  `finito_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `copia_stato` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `copia_errore` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `copia_tentativi` tinyint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `esecuzioni_backup_utente_id_foreign` (`utente_id`),
  KEY `esecuzioni_backup_stato_index` (`stato`),
  KEY `esecuzioni_backup_copia_stato_index` (`copia_stato`),
  CONSTRAINT `esecuzioni_backup_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `esercizi`;
CREATE TABLE `esercizi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dal` date NOT NULL,
  `al` date NOT NULL,
  `chiuso_il` datetime NOT NULL,
  `chiuso_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `riunione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rendiconto` json NOT NULL,
  `riaperto_il` datetime DEFAULT NULL,
  `riaperto_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `motivo_riapertura` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `esercizi_chiuso_da_foreign` (`chiuso_da`),
  KEY `esercizi_riunione_id_foreign` (`riunione_id`),
  KEY `esercizi_riaperto_da_foreign` (`riaperto_da`),
  KEY `esercizi_associazione_id_dal_al_index` (`associazione_id`,`dal`,`al`),
  CONSTRAINT `esercizi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `esercizi_chiuso_da_foreign` FOREIGN KEY (`chiuso_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `esercizi_riaperto_da_foreign` FOREIGN KEY (`riaperto_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `esercizi_riunione_id_foreign` FOREIGN KEY (`riunione_id`) REFERENCES `riunioni` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `esportazioni`;
CREATE TABLE `esportazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `richiesta_da` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL,
  `avanzamento` mediumtext COLLATE utf8mb4_unicode_ci,
  `parti` text COLLATE utf8mb4_unicode_ci,
  `scade_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `tipo` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'completa',
  `anno` smallint unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `esportazioni_associazione_id_foreign` (`associazione_id`),
  KEY `esportazioni_utente_id_foreign` (`utente_id`),
  CONSTRAINT `esportazioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `esportazioni_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `estratto_conto_righe`;
CREATE TABLE `estratto_conto_righe` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(10,2) NOT NULL,
  `data` date NOT NULL,
  `descrizione` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `metodo` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `origine_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `origine_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `progressivo` smallint unsigned NOT NULL DEFAULT '1',
  `storno_di_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `manuale` tinyint(1) NOT NULL DEFAULT '0',
  `registrato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_estratto_conto_origine` (`origine_type`,`origine_id`,`tipo`,`progressivo`),
  UNIQUE KEY `estratto_conto_righe_storno_di_id_unique` (`storno_di_id`),
  KEY `estratto_conto_righe_associazione_id_socio_id_index` (`associazione_id`,`socio_id`),
  KEY `estratto_conto_righe_socio_id_foreign` (`socio_id`),
  CONSTRAINT `estratto_conto_righe_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `estratto_conto_righe_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `eventi`;
CREATE TABLE `eventi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `titolo` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `data_evento` datetime NOT NULL,
  `data_fine` datetime DEFAULT NULL,
  `luogo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stato_pubblicazione` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'bozza',
  `capienza` int unsigned DEFAULT NULL,
  `prezzo` decimal(10,2) NOT NULL DEFAULT '0.00',
  `budget` decimal(10,2) DEFAULT NULL,
  `iscrizioni_dal` datetime DEFAULT NULL,
  `iscrizioni_al` datetime DEFAULT NULL,
  `iscrizioni_aperte` tinyint(1) NOT NULL DEFAULT '1',
  `richiede_approvazione` tinyint(1) NOT NULL DEFAULT '0',
  `max_posti_per_prenotazione` tinyint unsigned NOT NULL DEFAULT '4',
  `lista_attesa_attiva` tinyint(1) NOT NULL DEFAULT '1',
  `annullamento_entro_ore` smallint unsigned NOT NULL DEFAULT '24',
  `immagine_url` text COLLATE utf8mb4_unicode_ci,
  `serie_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `solo_soci` tinyint(1) NOT NULL DEFAULT '0',
  `spazio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `progetto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `corso_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `istruttore_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `galleria_pubblica` tinyint(1) NOT NULL DEFAULT '0',
  `google_event_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `prezzo_senza_tariffe` decimal(10,2) DEFAULT NULL,
  `acconto_percentuale` tinyint unsigned DEFAULT NULL,
  `saldo_giorni_prima` smallint unsigned NOT NULL DEFAULT '7',
  `acconto_rimborsabile` tinyint(1) NOT NULL DEFAULT '1',
  `annullato_at` datetime DEFAULT NULL,
  `rinviato_at` datetime DEFAULT NULL,
  `rinviato_dal` datetime DEFAULT NULL,
  `rinvio_entro` date DEFAULT NULL,
  `avviso_cambio` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `revisione` int unsigned NOT NULL DEFAULT '0',
  `attestato` json DEFAULT NULL,
  `dati_partecipanti` json DEFAULT NULL,
  `telegram_inviato_at` timestamp NULL DEFAULT NULL,
  `latitudine` decimal(9,6) DEFAULT NULL,
  `longitudine` decimal(9,6) DEFAULT NULL,
  `scheda_uscita` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `eventi_associazione_id_index` (`associazione_id`),
  KEY `eventi_assoc_stato_data_index` (`associazione_id`,`stato_pubblicazione`,`data_evento`),
  KEY `eventi_serie_id_index` (`serie_id`),
  KEY `eventi_spazio_id_foreign` (`spazio_id`),
  KEY `eventi_progetto_id_foreign` (`progetto_id`),
  KEY `eventi_sede_id_index` (`sede_id`),
  KEY `eventi_corso_id_index` (`corso_id`),
  KEY `eventi_istruttore_id_index` (`istruttore_id`),
  CONSTRAINT `eventi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `eventi_corso_id_foreign` FOREIGN KEY (`corso_id`) REFERENCES `corsi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `eventi_istruttore_id_foreign` FOREIGN KEY (`istruttore_id`) REFERENCES `istruttori` (`id`) ON DELETE SET NULL,
  CONSTRAINT `eventi_progetto_id_foreign` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `eventi_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `eventi_spazio_id_foreign` FOREIGN KEY (`spazio_id`) REFERENCES `spazi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `eventi_partecipanti`;
CREATE TABLE `eventi_partecipanti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato_partecipazione` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Non Partecipa',
  `data_conferma` timestamp NULL DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_partecipation` (`evento_id`,`socio_id`),
  KEY `eventi_partecipanti_associazione_id_index` (`associazione_id`),
  KEY `eventi_partecipanti_socio_id_index` (`socio_id`),
  CONSTRAINT `eventi_partecipanti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `eventi_partecipanti_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE CASCADE,
  CONSTRAINT `eventi_partecipanti_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `failed_jobs`;
CREATE TABLE `failed_jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `connection` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `queue` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `exception` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`),
  KEY `failed_jobs_connection_queue_failed_at_index` (`connection`,`queue`,`failed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `fasce_appuntamento`;
CREATE TABLE `fasce_appuntamento` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `giorno` tinyint unsigned NOT NULL,
  `dalle` varchar(5) COLLATE utf8mb4_unicode_ci NOT NULL,
  `alle` varchar(5) COLLATE utf8mb4_unicode_ci NOT NULL,
  `durata` smallint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fasce_appuntamento_associazione_id_foreign` (`associazione_id`),
  KEY `fasce_appuntamento_sede_id_foreign` (`sede_id`),
  CONSTRAINT `fasce_appuntamento_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fasce_appuntamento_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `fatture_emesse`;
CREATE TABLE `fatture_emesse` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contatto_esterno_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fattura_collegata_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo` varchar(4) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'TD01',
  `stato` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'bozza',
  `anno` smallint unsigned DEFAULT NULL,
  `numero` int unsigned DEFAULT NULL,
  `progressivo_invio` int unsigned DEFAULT NULL,
  `data` date NOT NULL,
  `scadenza` date DEFAULT NULL,
  `causale` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cliente` json DEFAULT NULL,
  `righe` json NOT NULL,
  `aliquota_iva` decimal(5,2) NOT NULL,
  `natura_iva` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `riferimento_normativo` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `esigibilita` varchar(1) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'I',
  `bollo` tinyint(1) NOT NULL DEFAULT '0',
  `imponibile` decimal(12,2) NOT NULL DEFAULT '0.00',
  `imposta` decimal(12,2) NOT NULL DEFAULT '0.00',
  `totale` decimal(12,2) NOT NULL DEFAULT '0.00',
  `xml` longtext COLLATE utf8mb4_unicode_ci,
  `incassata_il` date DEFAULT NULL,
  `compensata` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fatture_emesse_numero` (`associazione_id`,`anno`,`numero`),
  KEY `fatture_emesse_contatto_esterno_id_foreign` (`contatto_esterno_id`),
  KEY `fatture_emesse_fattura_collegata_id_foreign` (`fattura_collegata_id`),
  CONSTRAINT `fatture_emesse_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fatture_emesse_contatto_esterno_id_foreign` FOREIGN KEY (`contatto_esterno_id`) REFERENCES `contatti_esterni` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fatture_emesse_fattura_collegata_id_foreign` FOREIGN KEY (`fattura_collegata_id`) REFERENCES `fatture_emesse` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `fatture_ricevute`;
CREATE TABLE `fatture_ricevute` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contatto_esterno_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `categoria_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo` varchar(4) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'TD01',
  `fornitore` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` date NOT NULL,
  `scadenza` date DEFAULT NULL,
  `descrizione` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `aliquota_iva` decimal(5,2) DEFAULT NULL,
  `imposta` decimal(12,2) NOT NULL DEFAULT '0.00',
  `totale` decimal(12,2) NOT NULL,
  `ritenuta` decimal(12,2) NOT NULL DEFAULT '0.00',
  `pagata_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `iban` varchar(34) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `modalita_pagamento` varchar(4) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pagamento_diverso` tinyint(1) NOT NULL DEFAULT '0',
  `iban_confermato` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `fatture_ricevute_contatto_esterno_id_foreign` (`contatto_esterno_id`),
  KEY `fatture_ricevute_categoria_id_foreign` (`categoria_id`),
  KEY `fatture_ricevute_associazione_id_scadenza_index` (`associazione_id`,`scadenza`),
  CONSTRAINT `fatture_ricevute_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fatture_ricevute_categoria_id_foreign` FOREIGN KEY (`categoria_id`) REFERENCES `categorie_movimento` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fatture_ricevute_contatto_esterno_id_foreign` FOREIGN KEY (`contatto_esterno_id`) REFERENCES `contatti_esterni` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `feedback_eventi`;
CREATE TABLE `feedback_eventi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prenotazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `voto` tinyint unsigned DEFAULT NULL,
  `commento` text COLLATE utf8mb4_unicode_ci,
  `token` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `inviato_at` datetime DEFAULT NULL,
  `compilato_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `feedback_eventi_prenotazione_id_unique` (`prenotazione_id`),
  UNIQUE KEY `feedback_eventi_token_unique` (`token`),
  KEY `idx_feedback_evento_compilato` (`evento_id`,`compilato_at`),
  KEY `feedback_eventi_associazione_id_index` (`associazione_id`),
  CONSTRAINT `feedback_eventi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `feedback_eventi_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE CASCADE,
  CONSTRAINT `feedback_eventi_prenotazione_id_foreign` FOREIGN KEY (`prenotazione_id`) REFERENCES `prenotazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `firme_documento`;
CREATE TABLE `firme_documento` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `richiesta_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `canale` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice_scade_il` timestamp NULL DEFAULT NULL,
  `tentativi` smallint unsigned NOT NULL DEFAULT '0',
  `codici_oggi` smallint unsigned NOT NULL DEFAULT '0',
  `codici_il` date DEFAULT NULL,
  `firmatario` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `in_qualita_di` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `firmato_il` timestamp NULL DEFAULT NULL,
  `rifiutato_il` timestamp NULL DEFAULT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `firme_documento_richiesta_id_socio_id_unique` (`richiesta_id`,`socio_id`),
  KEY `firme_documento_associazione_id_foreign` (`associazione_id`),
  KEY `firme_documento_socio_id_foreign` (`socio_id`),
  CONSTRAINT `firme_documento_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `firme_documento_richiesta_id_foreign` FOREIGN KEY (`richiesta_id`) REFERENCES `richieste_firma` (`id`) ON DELETE CASCADE,
  CONSTRAINT `firme_documento_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `firme_modulo`;
CREATE TABLE `firme_modulo` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `documento_socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `firmatario_nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `in_qualita_di` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL,
  `modalita` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'disegnata',
  `origine` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `testo_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `firmata_at` datetime NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `firme_modulo_associazione_id_firmata_at_index` (`associazione_id`,`firmata_at`),
  KEY `firme_modulo_socio_id_index` (`socio_id`),
  KEY `firme_modulo_documento_socio_id_index` (`documento_socio_id`),
  CONSTRAINT `firme_modulo_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `firme_modulo_documento_socio_id_foreign` FOREIGN KEY (`documento_socio_id`) REFERENCES `documenti_socio` (`id`) ON DELETE SET NULL,
  CONSTRAINT `firme_modulo_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `giroconti`;
CREATE TABLE `giroconti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `da_conto_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `a_conto_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` date NOT NULL,
  `importo` decimal(12,2) NOT NULL,
  `descrizione` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `registrato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `giroconti_associazione_id_foreign` (`associazione_id`),
  KEY `giroconti_da_conto_id_foreign` (`da_conto_id`),
  KEY `giroconti_a_conto_id_foreign` (`a_conto_id`),
  KEY `giroconti_registrato_da_foreign` (`registrato_da`),
  CONSTRAINT `giroconti_a_conto_id_foreign` FOREIGN KEY (`a_conto_id`) REFERENCES `conti` (`id`) ON DELETE CASCADE,
  CONSTRAINT `giroconti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `giroconti_da_conto_id_foreign` FOREIGN KEY (`da_conto_id`) REFERENCES `conti` (`id`) ON DELETE CASCADE,
  CONSTRAINT `giroconti_registrato_da_foreign` FOREIGN KEY (`registrato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `gruppi_dinamici`;
CREATE TABLE `gruppi_dinamici` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome_gruppo` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `filtri_json` json NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gruppi_dinamici_associazione_id_nome_gruppo_unique` (`associazione_id`,`nome_gruppo`),
  CONSTRAINT `gruppi_dinamici_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `health_check_result_history_items`;
CREATE TABLE `health_check_result_history_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `check_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `check_label` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `notification_message` text COLLATE utf8mb4_unicode_ci,
  `short_summary` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `meta` json NOT NULL,
  `ended_at` timestamp NOT NULL,
  `batch` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `health_check_result_history_items_created_at_index` (`created_at`),
  KEY `health_check_result_history_items_batch_index` (`batch`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `importazioni`;
CREATE TABLE `importazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'completata',
  `nome_file` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `percorso_file` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `formato_file` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `intestazioni` json DEFAULT NULL,
  `mappatura` json DEFAULT NULL,
  `riga_successiva` int unsigned NOT NULL DEFAULT '0',
  `righe_totali` int unsigned DEFAULT NULL,
  `stato_blocchi` longtext COLLATE utf8mb4_unicode_ci,
  `righe_lette` int unsigned NOT NULL DEFAULT '0',
  `create` int unsigned NOT NULL DEFAULT '0',
  `aggiornate` int unsigned NOT NULL DEFAULT '0',
  `scartate` int unsigned NOT NULL DEFAULT '0',
  `invariate` int unsigned NOT NULL DEFAULT '0',
  `non_trovate` int unsigned NOT NULL DEFAULT '0',
  `durata_ms` int unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `importazioni_associazione_id_created_at_index` (`associazione_id`,`created_at`),
  KEY `importazioni_utente_id_foreign` (`utente_id`),
  KEY `importazioni_stato_updated_at_index` (`stato`,`updated_at`),
  CONSTRAINT `importazioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `importazioni_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `importazioni_errori`;
CREATE TABLE `importazioni_errori` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `importazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `riga` int unsigned NOT NULL,
  `colonna` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `motivo` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `valore` text COLLATE utf8mb4_unicode_ci,
  `dati` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `importazioni_errori_importazione_id_riga_index` (`importazione_id`,`riga`),
  CONSTRAINT `importazioni_errori_importazione_id_foreign` FOREIGN KEY (`importazione_id`) REFERENCES `importazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `incassi_online`;
CREATE TABLE `incassi_online` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `movimento_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `gateway` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `transazione` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` date NOT NULL,
  `lordo` decimal(12,2) NOT NULL,
  `commissione` decimal(12,2) DEFAULT NULL,
  `commissione_ricavata` tinyint(1) NOT NULL DEFAULT '0',
  `giroconto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `incassi_online_movimento_id_unique` (`movimento_id`),
  KEY `incassi_online_associazione_id_foreign` (`associazione_id`),
  KEY `incassi_online_giroconto_id_foreign` (`giroconto_id`),
  CONSTRAINT `incassi_online_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `incassi_online_giroconto_id_foreign` FOREIGN KEY (`giroconto_id`) REFERENCES `giroconti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `incassi_online_movimento_id_foreign` FOREIGN KEY (`movimento_id`) REFERENCES `movimenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `interventi`;
CREATE TABLE `interventi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `beneficiario_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_servizio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `progetto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data` date NOT NULL,
  `quantita` decimal(8,2) NOT NULL DEFAULT '1.00',
  `registrato_da` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `interventi_beneficiario_id_foreign` (`beneficiario_id`),
  KEY `interventi_tipo_servizio_id_foreign` (`tipo_servizio_id`),
  KEY `interventi_progetto_id_foreign` (`progetto_id`),
  KEY `interventi_socio_id_foreign` (`socio_id`),
  KEY `idx_interventi_data` (`associazione_id`,`data`),
  CONSTRAINT `interventi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `interventi_beneficiario_id_foreign` FOREIGN KEY (`beneficiario_id`) REFERENCES `beneficiari` (`id`) ON DELETE CASCADE,
  CONSTRAINT `interventi_progetto_id_foreign` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `interventi_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL,
  CONSTRAINT `interventi_tipo_servizio_id_foreign` FOREIGN KEY (`tipo_servizio_id`) REFERENCES `tipi_servizio` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `interventi_attrezzatura`;
CREATE TABLE `interventi_attrezzatura` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attrezzatura_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `controllo_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `descrizione` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` date NOT NULL,
  `costo` decimal(10,2) DEFAULT NULL,
  `nota` text COLLATE utf8mb4_unicode_ci,
  `scadenza_precedente` date DEFAULT NULL,
  `prossima_data` date DEFAULT NULL,
  `registrato_da` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `interventi_attrezzatura_associazione_id_foreign` (`associazione_id`),
  KEY `interventi_attrezzatura_controllo_id_foreign` (`controllo_id`),
  KEY `interventi_attrezzatura_attrezzatura_id_data_index` (`attrezzatura_id`,`data`),
  CONSTRAINT `interventi_attrezzatura_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `interventi_attrezzatura_attrezzatura_id_foreign` FOREIGN KEY (`attrezzatura_id`) REFERENCES `attrezzature` (`id`) ON DELETE CASCADE,
  CONSTRAINT `interventi_attrezzatura_controllo_id_foreign` FOREIGN KEY (`controllo_id`) REFERENCES `controlli_attrezzatura` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `iscrizioni_corso`;
CREATE TABLE `iscrizioni_corso` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `corso_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `piano_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'attiva',
  `data_iscrizione` date NOT NULL,
  `data_inizio` date DEFAULT NULL,
  `data_fine` date DEFAULT NULL,
  `periodi` smallint unsigned NOT NULL DEFAULT '1',
  `quota_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `genera_quota` tinyint(1) NOT NULL DEFAULT '1',
  `attivata_at` timestamp NULL DEFAULT NULL,
  `quote_tolte_al_ritiro` json DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `online` tinyint(1) NOT NULL DEFAULT '0',
  `paga_entro` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `iscrizioni_corso_corso_id_socio_id_unique` (`corso_id`,`socio_id`),
  KEY `iscrizioni_corso_associazione_id_stato_index` (`associazione_id`,`stato`),
  KEY `iscrizioni_corso_socio_id_index` (`socio_id`),
  KEY `iscrizioni_corso_piano_id_index` (`piano_id`),
  KEY `iscrizioni_corso_quota_id_index` (`quota_id`),
  KEY `iscrizioni_corso_paga_entro_index` (`paga_entro`),
  CONSTRAINT `iscrizioni_corso_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `iscrizioni_corso_corso_id_foreign` FOREIGN KEY (`corso_id`) REFERENCES `corsi` (`id`) ON DELETE CASCADE,
  CONSTRAINT `iscrizioni_corso_piano_id_foreign` FOREIGN KEY (`piano_id`) REFERENCES `piani_abbonamento` (`id`) ON DELETE SET NULL,
  CONSTRAINT `iscrizioni_corso_quota_id_foreign` FOREIGN KEY (`quota_id`) REFERENCES `quote` (`id`) ON DELETE SET NULL,
  CONSTRAINT `iscrizioni_corso_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `iscrizioni_corso_periodi`;
CREATE TABLE `iscrizioni_corso_periodi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `iscrizione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `periodo_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data_inizio` date NOT NULL,
  `data_fine` date NOT NULL,
  `prezzo` decimal(10,2) NOT NULL DEFAULT '0.00',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `iscrizioni_corso_periodi_iscrizione_id_periodo_id_unique` (`iscrizione_id`,`periodo_id`),
  KEY `iscrizioni_corso_periodi_periodo_id_index` (`periodo_id`),
  KEY `iscrizioni_corso_periodi_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `iscrizioni_corso_periodi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `iscrizioni_corso_periodi_iscrizione_id_foreign` FOREIGN KEY (`iscrizione_id`) REFERENCES `iscrizioni_corso` (`id`) ON DELETE CASCADE,
  CONSTRAINT `iscrizioni_corso_periodi_periodo_id_foreign` FOREIGN KEY (`periodo_id`) REFERENCES `periodi_corso` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `iscrizioni_corso_servizi`;
CREATE TABLE `iscrizioni_corso_servizi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `iscrizione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `servizio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prezzo` decimal(10,2) NOT NULL DEFAULT '0.00',
  `per_periodo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `iscrizioni_corso_servizi_iscrizione_id_servizio_id_unique` (`iscrizione_id`,`servizio_id`),
  KEY `iscrizioni_corso_servizi_servizio_id_index` (`servizio_id`),
  KEY `iscrizioni_corso_servizi_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `iscrizioni_corso_servizi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `iscrizioni_corso_servizi_iscrizione_id_foreign` FOREIGN KEY (`iscrizione_id`) REFERENCES `iscrizioni_corso` (`id`) ON DELETE CASCADE,
  CONSTRAINT `iscrizioni_corso_servizi_servizio_id_foreign` FOREIGN KEY (`servizio_id`) REFERENCES `servizi_corso` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `iscrizioni_da_confermare`;
CREATE TABLE `iscrizioni_da_confermare` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dati_form` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `allegati` text COLLATE utf8mb4_unicode_ci,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `referral_codice` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `scade_at` datetime NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `iscrizioni_da_confermare_associazione_id_email_index` (`associazione_id`,`email`),
  KEY `iscrizioni_da_confermare_scade_at_index` (`scade_at`),
  CONSTRAINT `iscrizioni_da_confermare_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `iscrizioni_push`;
CREATE TABLE `iscrizioni_push` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `impronta` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `endpoint` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `p256dh` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `auth` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `iscrizioni_push_impronta_unique` (`impronta`),
  KEY `iscrizioni_push_associazione_id_foreign` (`associazione_id`),
  KEY `iscrizioni_push_socio_id_foreign` (`socio_id`),
  CONSTRAINT `iscrizioni_push_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `iscrizioni_push_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `istruttori`;
CREATE TABLE `istruttori` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cognome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `qualifica` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo_rapporto` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'collaborazione',
  `tipo_compenso` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'orario',
  `tariffa_oraria` decimal(8,2) DEFAULT NULL,
  `percentuale` decimal(5,2) DEFAULT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `vede_schede_minori` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `istruttori_associazione_id_attivo_index` (`associazione_id`,`attivo`),
  KEY `istruttori_socio_id_index` (`socio_id`),
  CONSTRAINT `istruttori_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `istruttori_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `job_batches`;
CREATE TABLE `job_batches` (
  `id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `total_jobs` int NOT NULL,
  `pending_jobs` int NOT NULL,
  `failed_jobs` int NOT NULL,
  `failed_job_ids` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `options` mediumtext COLLATE utf8mb4_unicode_ci,
  `cancelled_at` int DEFAULT NULL,
  `created_at` int NOT NULL,
  `finished_at` int DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `jobs`;
CREATE TABLE `jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `attempts` smallint unsigned NOT NULL,
  `reserved_at` int unsigned DEFAULT NULL,
  `available_at` int unsigned NOT NULL,
  `created_at` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `lettera_destinatari`;
CREATE TABLE `lettera_destinatari` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `lettera_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(10,2) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `quota_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `lettera_destinatari_lettera_id_socio_id_unique` (`lettera_id`,`socio_id`),
  KEY `lettera_destinatari_associazione_id_foreign` (`associazione_id`),
  KEY `lettera_destinatari_socio_id_foreign` (`socio_id`),
  KEY `lettera_destinatari_quota_id_foreign` (`quota_id`),
  CONSTRAINT `lettera_destinatari_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `lettera_destinatari_lettera_id_foreign` FOREIGN KEY (`lettera_id`) REFERENCES `lettere` (`id`) ON DELETE CASCADE,
  CONSTRAINT `lettera_destinatari_quota_id_foreign` FOREIGN KEY (`quota_id`) REFERENCES `quote` (`id`) ON DELETE SET NULL,
  CONSTRAINT `lettera_destinatari_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `lettere`;
CREATE TABLE `lettere` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `oggetto` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `testo` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `creata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `lettere_creata_da_foreign` (`creata_da`),
  KEY `lettere_associazione_id_created_at_index` (`associazione_id`,`created_at`),
  CONSTRAINT `lettere_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `lettere_creata_da_foreign` FOREIGN KEY (`creata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `link_accesso`;
CREATE TABLE `link_accesso` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `guard` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `persona_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `impronta` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scade_il` datetime NOT NULL,
  `usato_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `link_accesso_token_hash_unique` (`token_hash`),
  KEY `link_accesso_associazione_id_foreign` (`associazione_id`),
  KEY `link_accesso_guard_persona_id_index` (`guard`,`persona_id`),
  KEY `link_accesso_scade_il_index` (`scade_il`),
  CONSTRAINT `link_accesso_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `mandati_sepa`;
CREATE TABLE `mandati_sepa` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `intestatario` varchar(70) COLLATE utf8mb4_unicode_ci NOT NULL,
  `iban` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `riferimento` varchar(35) COLLATE utf8mb4_unicode_ci NOT NULL,
  `firmato_il` date NOT NULL,
  `revocato_il` date DEFAULT NULL,
  `usato_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mandati_sepa_associazione_id_riferimento_unique` (`associazione_id`,`riferimento`),
  KEY `mandati_sepa_socio_id_foreign` (`socio_id`),
  CONSTRAINT `mandati_sepa_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mandati_sepa_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `manifestazioni_sorte`;
CREATE TABLE `manifestazioni_sorte` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `raccolta_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `estrazione_il` datetime NOT NULL,
  `luogo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `comune` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `finalita` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `biglietti` int unsigned DEFAULT NULL,
  `prezzo` decimal(8,2) DEFAULT NULL,
  `serie` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `esposizione` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `consegna` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `premi` mediumtext COLLATE utf8mb4_unicode_ci,
  `blocchetti` mediumtext COLLATE utf8mb4_unicode_ci,
  `cauzione_scade_il` date DEFAULT NULL,
  `monopoli_il` date DEFAULT NULL,
  `comunicata_il` date DEFAULT NULL,
  `invenduti` int unsigned DEFAULT NULL,
  `incaricato` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `premi_consegnati_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `manifestazioni_sorte_raccolta_id_foreign` (`raccolta_id`),
  KEY `manifestazioni_sorte_associazione_id_estrazione_il_index` (`associazione_id`,`estrazione_il`),
  CONSTRAINT `manifestazioni_sorte_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `manifestazioni_sorte_raccolta_id_foreign` FOREIGN KEY (`raccolta_id`) REFERENCES `raccolte_fondi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `mansione_requisiti`;
CREATE TABLE `mansione_requisiti` (
  `mansione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`mansione_id`,`tipo_id`),
  KEY `mansione_requisiti_tipo_id_foreign` (`tipo_id`),
  CONSTRAINT `mansione_requisiti_mansione_id_foreign` FOREIGN KEY (`mansione_id`) REFERENCES `mansioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mansione_requisiti_tipo_id_foreign` FOREIGN KEY (`tipo_id`) REFERENCES `tipi_abilitazione` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `mansioni`;
CREATE TABLE `mansioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `valore_orario` decimal(6,2) DEFAULT NULL,
  `pubblica` tinyint(1) NOT NULL DEFAULT '0',
  `impegno` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cosa_serve` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telegram_inviato_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_mansioni_assoc_nome` (`associazione_id`,`nome`),
  KEY `mansioni_associazione_id_index` (`associazione_id`),
  KEY `mansioni_sede_id_foreign` (`sede_id`),
  CONSTRAINT `mansioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mansioni_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `manuale_esecuzioni`;
CREATE TABLE `manuale_esecuzioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `pagina_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `avviata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `completata_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `manuale_esecuzioni_pagina_id_foreign` (`pagina_id`),
  KEY `manuale_esecuzioni_avviata_da_foreign` (`avviata_da`),
  KEY `manuale_esecuzioni_associazione_id_index` (`associazione_id`),
  CONSTRAINT `manuale_esecuzioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `manuale_esecuzioni_avviata_da_foreign` FOREIGN KEY (`avviata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `manuale_esecuzioni_pagina_id_foreign` FOREIGN KEY (`pagina_id`) REFERENCES `manuale_pagine` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `manuale_esecuzioni_passi`;
CREATE TABLE `manuale_esecuzioni_passi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `esecuzione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `indice` smallint unsigned NOT NULL,
  `testo` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `completato_at` datetime DEFAULT NULL,
  `completato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_manuale_esecuzioni_passi_indice` (`esecuzione_id`,`indice`),
  KEY `manuale_esecuzioni_passi_completato_da_foreign` (`completato_da`),
  KEY `manuale_esecuzioni_passi_associazione_id_index` (`associazione_id`),
  CONSTRAINT `manuale_esecuzioni_passi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `manuale_esecuzioni_passi_completato_da_foreign` FOREIGN KEY (`completato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `manuale_esecuzioni_passi_esecuzione_id_foreign` FOREIGN KEY (`esecuzione_id`) REFERENCES `manuale_esecuzioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `manuale_pagine`;
CREATE TABLE `manuale_pagine` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sezione` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contenuto` longtext COLLATE utf8mb4_unicode_ci,
  `passi` json DEFAULT NULL,
  `visibilita` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'staff',
  `responsabile_utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `revisionata_at` datetime DEFAULT NULL,
  `ordine` smallint unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_manuale_pagine_sezione` (`associazione_id`,`sezione`,`ordine`),
  KEY `manuale_pagine_responsabile_utente_id_foreign` (`responsabile_utente_id`),
  KEY `manuale_pagine_associazione_id_index` (`associazione_id`),
  CONSTRAINT `manuale_pagine_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `manuale_pagine_responsabile_utente_id_foreign` FOREIGN KEY (`responsabile_utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `media`;
CREATE TABLE `media` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `model_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `model_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `uuid` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `collection_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `file_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mime_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `disk` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `conversions_disk` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `size` bigint unsigned NOT NULL,
  `manipulations` json NOT NULL,
  `custom_properties` json NOT NULL,
  `generated_conversions` json NOT NULL,
  `responsive_images` json NOT NULL,
  `order_column` int unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `media_uuid_unique` (`uuid`),
  KEY `media_model_type_model_id_index` (`model_type`,`model_id`),
  KEY `media_order_column_index` (`order_column`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `migrations`;
CREATE TABLE `migrations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `batch` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `milestone_progetto`;
CREATE TABLE `milestone_progetto` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `progetto_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scadenza` date DEFAULT NULL,
  `completata_at` datetime DEFAULT NULL,
  `ordine` smallint unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_milestone_progetto_ordine` (`progetto_id`,`ordine`),
  KEY `milestone_progetto_associazione_id_index` (`associazione_id`),
  CONSTRAINT `milestone_progetto_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `milestone_progetto_progetto_id_foreign` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `model_has_permissions`;
CREATE TABLE `model_has_permissions` (
  `permission_id` bigint unsigned NOT NULL,
  `model_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `model_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`permission_id`,`model_id`,`model_type`),
  KEY `model_has_permissions_model_id_model_type_index` (`model_id`,`model_type`),
  CONSTRAINT `model_has_permissions_permission_id_foreign` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `model_has_roles`;
CREATE TABLE `model_has_roles` (
  `role_id` bigint unsigned NOT NULL,
  `model_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `model_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`role_id`,`model_id`,`model_type`),
  KEY `model_has_roles_model_id_model_type_index` (`model_id`,`model_type`),
  CONSTRAINT `model_has_roles_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `modelli_delibera`;
CREATE TABLE `modelli_delibera` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `codice` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `testo` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `modelli_delibera_associazione_id_codice_unique` (`associazione_id`,`codice`),
  CONSTRAINT `modelli_delibera_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `modelli_esportazione`;
CREATE TABLE `modelli_esportazione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `formato` varchar(4) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'xlsx',
  `separatore` varchar(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ';',
  `formato_data` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'd/m/Y',
  `con_intestazioni` tinyint(1) NOT NULL DEFAULT '1',
  `colonne` json NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `modelli_esportazione_associazione_id_foreign` (`associazione_id`),
  KEY `modelli_esportazione_user_id_foreign` (`user_id`),
  CONSTRAINT `modelli_esportazione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `modelli_esportazione_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `utenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `moduli`;
CREATE TABLE `moduli` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `campi` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `accesso` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `invito` char(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `pubblicato` tinyint(1) NOT NULL DEFAULT '0',
  `aperto_dal` datetime DEFAULT NULL,
  `aperto_al` datetime DEFAULT NULL,
  `limite` int unsigned DEFAULT NULL,
  `una_per_socio` tinyint(1) NOT NULL DEFAULT '0',
  `crea_attivita` tinyint(1) NOT NULL DEFAULT '0',
  `informativa` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `giorni_conservazione` smallint unsigned NOT NULL DEFAULT '365',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `senza_socio` tinyint(1) NOT NULL DEFAULT '0',
  `istruttoria` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `moduli_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `moduli_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `moduli_risposte`;
CREATE TABLE `moduli_risposte` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `modulo_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dati` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `informativa` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `elimina_il` datetime NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'nuova',
  `nota_interna` text COLLATE utf8mb4_unicode_ci,
  `progetto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `protocollo_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `moduli_risposte_associazione_id_foreign` (`associazione_id`),
  KEY `moduli_risposte_socio_id_foreign` (`socio_id`),
  KEY `moduli_risposte_modulo_id_created_at_index` (`modulo_id`,`created_at`),
  KEY `moduli_risposte_progetto_id_foreign` (`progetto_id`),
  KEY `moduli_risposte_protocollo_id_foreign` (`protocollo_id`),
  CONSTRAINT `moduli_risposte_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `moduli_risposte_modulo_id_foreign` FOREIGN KEY (`modulo_id`) REFERENCES `moduli` (`id`) ON DELETE CASCADE,
  CONSTRAINT `moduli_risposte_progetto_id_foreign` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `moduli_risposte_protocollo_id_foreign` FOREIGN KEY (`protocollo_id`) REFERENCES `protocollo` (`id`) ON DELETE SET NULL,
  CONSTRAINT `moduli_risposte_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `monitored_scheduled_task_log_items`;
CREATE TABLE `monitored_scheduled_task_log_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `monitored_scheduled_task_id` bigint unsigned NOT NULL,
  `type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `meta` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_scheduled_task_id` (`monitored_scheduled_task_id`),
  CONSTRAINT `fk_scheduled_task_id` FOREIGN KEY (`monitored_scheduled_task_id`) REFERENCES `monitored_scheduled_tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `monitored_scheduled_tasks`;
CREATE TABLE `monitored_scheduled_tasks` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cron_expression` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `timezone` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ping_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `last_started_at` datetime DEFAULT NULL,
  `last_finished_at` datetime DEFAULT NULL,
  `last_failed_at` datetime DEFAULT NULL,
  `last_skipped_at` datetime DEFAULT NULL,
  `registered_on_oh_dear_at` datetime DEFAULT NULL,
  `last_pinged_at` datetime DEFAULT NULL,
  `grace_time_in_minutes` int NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `movimenti`;
CREATE TABLE `movimenti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(10,2) NOT NULL,
  `data` date NOT NULL,
  `categoria_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `natura` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `aliquota_iva` decimal(5,2) DEFAULT NULL,
  `natura_iva` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `imponibile` decimal(10,2) DEFAULT NULL,
  `imposta` decimal(10,2) DEFAULT NULL,
  `imposta_detraibile` decimal(10,2) DEFAULT NULL,
  `progetto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `raccolta_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `descrizione` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `metodo` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `origine_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `origine_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `registrato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `conto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_movimenti_origine` (`origine_type`,`origine_id`),
  KEY `movimenti_origine_type_origine_id_index` (`origine_type`,`origine_id`),
  KEY `idx_movimenti_assoc_data` (`associazione_id`,`data`),
  KEY `idx_movimenti_assoc_tipo_data` (`associazione_id`,`tipo`,`data`),
  KEY `movimenti_registrato_da_foreign` (`registrato_da`),
  KEY `movimenti_associazione_id_index` (`associazione_id`),
  KEY `movimenti_categoria_id_index` (`categoria_id`),
  KEY `movimenti_progetto_id_index` (`progetto_id`),
  KEY `movimenti_sede_id_index` (`sede_id`),
  KEY `movimenti_raccolta_id_foreign` (`raccolta_id`),
  KEY `movimenti_conto_id_foreign` (`conto_id`),
  CONSTRAINT `movimenti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `movimenti_categoria_id_foreign` FOREIGN KEY (`categoria_id`) REFERENCES `categorie_movimento` (`id`) ON DELETE SET NULL,
  CONSTRAINT `movimenti_conto_id_foreign` FOREIGN KEY (`conto_id`) REFERENCES `conti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `movimenti_progetto_id_foreign` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `movimenti_raccolta_id_foreign` FOREIGN KEY (`raccolta_id`) REFERENCES `raccolte_fondi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `movimenti_registrato_da_foreign` FOREIGN KEY (`registrato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `movimenti_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `movimenti_ingresso`;
CREATE TABLE `movimenti_ingresso` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `registrato_il` timestamp NULL DEFAULT NULL,
  `con_chi` text COLLATE utf8mb4_unicode_ci,
  `operatore` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `movimenti_ingresso_associazione_id_foreign` (`associazione_id`),
  KEY `movimenti_ingresso_socio_id_foreign` (`socio_id`),
  KEY `movimenti_ingresso_evento_id_foreign` (`evento_id`),
  KEY `movimenti_ingresso_registrato_il_index` (`registrato_il`),
  CONSTRAINT `movimenti_ingresso_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `movimenti_ingresso_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `movimenti_ingresso_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `movimenti_ricorrenti`;
CREATE TABLE `movimenti_ricorrenti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(10,2) NOT NULL,
  `categoria_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `natura` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `progetto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `metodo` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `conto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ogni_mesi` tinyint unsigned NOT NULL,
  `giorno` tinyint unsigned NOT NULL,
  `prossima` date NOT NULL,
  `fino_al` date DEFAULT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `automatico` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `movimenti_ricorrenti_associazione_id_foreign` (`associazione_id`),
  KEY `movimenti_ricorrenti_sede_id_foreign` (`sede_id`),
  KEY `movimenti_ricorrenti_categoria_id_foreign` (`categoria_id`),
  KEY `movimenti_ricorrenti_progetto_id_foreign` (`progetto_id`),
  KEY `movimenti_ricorrenti_conto_id_foreign` (`conto_id`),
  KEY `idx_mov_ricorrenti_prossima` (`attivo`,`prossima`),
  CONSTRAINT `movimenti_ricorrenti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `movimenti_ricorrenti_categoria_id_foreign` FOREIGN KEY (`categoria_id`) REFERENCES `categorie_movimento` (`id`) ON DELETE SET NULL,
  CONSTRAINT `movimenti_ricorrenti_conto_id_foreign` FOREIGN KEY (`conto_id`) REFERENCES `conti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `movimenti_ricorrenti_progetto_id_foreign` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `movimenti_ricorrenti_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `newsletter_inviate`;
CREATE TABLE `newsletter_inviate` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `annunci_ids` json NOT NULL,
  `inviata_a` int unsigned NOT NULL DEFAULT '0',
  `inviata_at` datetime DEFAULT NULL,
  `inviata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_newsletter_assoc_data` (`associazione_id`,`inviata_at`),
  KEY `newsletter_inviate_inviata_da_foreign` (`inviata_da`),
  KEY `newsletter_inviate_associazione_id_index` (`associazione_id`),
  CONSTRAINT `newsletter_inviate_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `newsletter_inviate_inviata_da_foreign` FOREIGN KEY (`inviata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `note_socio`;
CREATE TABLE `note_socio` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `autore_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `testo` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `fissata` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `autore_etichetta` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_note_socio_socio_fissata` (`socio_id`,`fissata`),
  KEY `note_socio_autore_id_foreign` (`autore_id`),
  KEY `note_socio_associazione_id_index` (`associazione_id`),
  CONSTRAINT `note_socio_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `note_socio_autore_id_foreign` FOREIGN KEY (`autore_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `note_socio_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `notifications`;
CREATE TABLE `notifications` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `notifiable_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `notifiable_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `notifications_notifiable_type_notifiable_id_index` (`notifiable_type`,`notifiable_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `nuclei`;
CREATE TABLE `nuclei` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `capofamiglia_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `nuclei_capofamiglia_id_foreign` (`capofamiglia_id`),
  KEY `nuclei_associazione_id_index` (`associazione_id`),
  CONSTRAINT `nuclei_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `nuclei_capofamiglia_id_foreign` FOREIGN KEY (`capofamiglia_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `ore_istruttori`;
CREATE TABLE `ore_istruttori` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `istruttore_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `corso_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data` date NOT NULL,
  `ore` decimal(5,2) NOT NULL,
  `tariffa_applicata` decimal(8,2) DEFAULT NULL,
  `importo` decimal(10,2) NOT NULL DEFAULT '0.00',
  `origine` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'manuale',
  `compenso_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `registrato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ore_istruttori_istruttore_id_evento_id_unique` (`istruttore_id`,`evento_id`),
  KEY `ore_istruttori_associazione_id_data_index` (`associazione_id`,`data`),
  KEY `ore_istruttori_corso_id_index` (`corso_id`),
  KEY `ore_istruttori_evento_id_index` (`evento_id`),
  KEY `ore_istruttori_compenso_id_index` (`compenso_id`),
  KEY `ore_istruttori_registrato_da_index` (`registrato_da`),
  CONSTRAINT `ore_istruttori_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ore_istruttori_compenso_id_foreign` FOREIGN KEY (`compenso_id`) REFERENCES `compensi_istruttori` (`id`) ON DELETE SET NULL,
  CONSTRAINT `ore_istruttori_corso_id_foreign` FOREIGN KEY (`corso_id`) REFERENCES `corsi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `ore_istruttori_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `ore_istruttori_istruttore_id_foreign` FOREIGN KEY (`istruttore_id`) REFERENCES `istruttori` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ore_istruttori_registrato_da_foreign` FOREIGN KEY (`registrato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `pagamenti_cumulativi`;
CREATE TABLE `pagamenti_cumulativi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice` varchar(8) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(10,2) NOT NULL,
  `gateway` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gateway_transaction_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `incassato_il` datetime DEFAULT NULL,
  `riepilogo_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pagamenti_cumulativi_associazione_id_codice_unique` (`associazione_id`,`codice`),
  KEY `pagamenti_cumulativi_account_id_foreign` (`account_id`),
  KEY `pagamenti_cumulativi_socio_id_foreign` (`socio_id`),
  CONSTRAINT `pagamenti_cumulativi_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `pagamenti_cumulativi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pagamenti_cumulativi_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `pagamenti_da_verificare`;
CREATE TABLE `pagamenti_da_verificare` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `quota_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gateway` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `transaction_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `importo` decimal(10,2) DEFAULT NULL,
  `ricevuto_il` datetime NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'da_verificare',
  `nota` text COLLATE utf8mb4_unicode_ci,
  `registrato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `risolto_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `risolto_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pagamenti_da_verificare_transazione` (`gateway`,`transaction_id`),
  KEY `pagamenti_da_verificare_associazione_id_stato_index` (`associazione_id`,`stato`),
  KEY `pagamenti_da_verificare_quota_id_foreign` (`quota_id`),
  KEY `pagamenti_da_verificare_socio_id_foreign` (`socio_id`),
  CONSTRAINT `pagamenti_da_verificare_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pagamenti_da_verificare_quota_id_foreign` FOREIGN KEY (`quota_id`) REFERENCES `quote` (`id`) ON DELETE SET NULL,
  CONSTRAINT `pagamenti_da_verificare_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `pagamenti_prenotazione`;
CREATE TABLE `pagamenti_prenotazione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prenotazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(10,2) NOT NULL,
  `entro` date DEFAULT NULL,
  `rimborsabile` tinyint(1) NOT NULL DEFAULT '1',
  `gateway` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gateway_transaction_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pagato_at` datetime DEFAULT NULL,
  `sollecitato_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pagamenti_prenotazione_prenotazione_id_tipo_unique` (`prenotazione_id`,`tipo`),
  KEY `pagamenti_prenotazione_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `pagamenti_prenotazione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pagamenti_prenotazione_prenotazione_id_foreign` FOREIGN KEY (`prenotazione_id`) REFERENCES `prenotazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `pagamenti_satispay`;
CREATE TABLE `pagamenti_satispay` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `pagamento_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `chiuso_il` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pagamenti_satispay_associazione_id_pagamento_id_unique` (`associazione_id`,`pagamento_id`),
  KEY `pagamenti_satispay_chiuso_il_created_at_index` (`chiuso_il`,`created_at`),
  CONSTRAINT `pagamenti_satispay_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `pagamento_cumulativo_righe`;
CREATE TABLE `pagamento_cumulativo_righe` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `pagamento_cumulativo_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `quota_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `posizione` smallint unsigned NOT NULL,
  `descrizione` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(10,2) NOT NULL,
  `esito` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pagamento_cumulativo_righe_associazione_id_foreign` (`associazione_id`),
  KEY `pagamento_cumulativo_righe_pagamento_cumulativo_id_foreign` (`pagamento_cumulativo_id`),
  KEY `pagamento_cumulativo_righe_quota_id_foreign` (`quota_id`),
  KEY `pagamento_cumulativo_righe_socio_id_foreign` (`socio_id`),
  CONSTRAINT `pagamento_cumulativo_righe_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pagamento_cumulativo_righe_pagamento_cumulativo_id_foreign` FOREIGN KEY (`pagamento_cumulativo_id`) REFERENCES `pagamenti_cumulativi` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pagamento_cumulativo_righe_quota_id_foreign` FOREIGN KEY (`quota_id`) REFERENCES `quote` (`id`) ON DELETE SET NULL,
  CONSTRAINT `pagamento_cumulativo_righe_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `passaggi_auto`;
CREATE TABLE `passaggi_auto` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `convocazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `da_tutore` tinyint(1) NOT NULL DEFAULT '0',
  `posti` tinyint unsigned NOT NULL,
  `partenza` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nota` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `passaggi_auto_associazione_id_foreign` (`associazione_id`),
  KEY `passaggi_auto_evento_id_foreign` (`evento_id`),
  KEY `passaggi_auto_convocazione_id_foreign` (`convocazione_id`),
  KEY `passaggi_auto_socio_id_foreign` (`socio_id`),
  KEY `passaggi_auto_account_id_foreign` (`account_id`),
  CONSTRAINT `passaggi_auto_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `passaggi_auto_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `passaggi_auto_convocazione_id_foreign` FOREIGN KEY (`convocazione_id`) REFERENCES `convocazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `passaggi_auto_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE CASCADE,
  CONSTRAINT `passaggi_auto_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `passaggi_auto_posti`;
CREATE TABLE `passaggi_auto_posti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `passaggio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `da_tutore` tinyint(1) NOT NULL DEFAULT '0',
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `passaggi_auto_posti_associazione_id_foreign` (`associazione_id`),
  KEY `passaggi_auto_posti_passaggio_id_foreign` (`passaggio_id`),
  KEY `passaggi_auto_posti_socio_id_foreign` (`socio_id`),
  KEY `passaggi_auto_posti_account_id_foreign` (`account_id`),
  CONSTRAINT `passaggi_auto_posti_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `passaggi_auto_posti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `passaggi_auto_posti_passaggio_id_foreign` FOREIGN KEY (`passaggio_id`) REFERENCES `passaggi_auto` (`id`) ON DELETE CASCADE,
  CONSTRAINT `passaggi_auto_posti_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `passaggi_consegne`;
CREATE TABLE `passaggi_consegne` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `persona` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `incarico` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data` date NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'aperto',
  `note` text COLLATE utf8mb4_unicode_ci,
  `chiuso_il` datetime DEFAULT NULL,
  `chiuso_da` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `passaggi_consegne_associazione_id_foreign` (`associazione_id`),
  KEY `passaggi_consegne_socio_id_foreign` (`socio_id`),
  KEY `passaggi_consegne_utente_id_foreign` (`utente_id`),
  CONSTRAINT `passaggi_consegne_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `passaggi_consegne_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL,
  CONSTRAINT `passaggi_consegne_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `passaggi_consegne_voci`;
CREATE TABLE `passaggi_consegne_voci` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `passaggio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `riferimento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `titolo` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dettaglio` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `esito` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'da_fare',
  `passata_a` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nota` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fatta_il` datetime DEFAULT NULL,
  `fatta_da` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `passaggi_consegne_voci_unica` (`passaggio_id`,`tipo`,`riferimento_id`),
  KEY `passaggi_consegne_voci_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `passaggi_consegne_voci_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `passaggi_consegne_voci_passaggio_id_foreign` FOREIGN KEY (`passaggio_id`) REFERENCES `passaggi_consegne` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `passkey_soci`;
CREATE TABLE `passkey_soci` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `credential_id` varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `credential` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `passkey_soci_credential_id_unique` (`credential_id`),
  KEY `passkey_soci_associazione_id_foreign` (`associazione_id`),
  KEY `passkey_soci_socio_id_foreign` (`socio_id`),
  CONSTRAINT `passkey_soci_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `passkey_soci_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `password_reset_tokens`;
CREATE TABLE `password_reset_tokens` (
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `payment_gateway_settings`;
CREATE TABLE `payment_gateway_settings` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stripe_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `stripe_publishable_key` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT '',
  `stripe_secret_key_encrypted` text COLLATE utf8mb4_unicode_ci,
  `stripe_webhook_secret_encrypted` text COLLATE utf8mb4_unicode_ci,
  `stripe_ricorrenti` tinyint(1) NOT NULL DEFAULT '0',
  `paypal_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `paypal_client_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT '',
  `paypal_client_secret_encrypted` text COLLATE utf8mb4_unicode_ci,
  `paypal_mode` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'sandbox',
  `paypal_webhook_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT '',
  `satispay_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `satispay_mode` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'live',
  `satispay_key_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `satispay_private_key_encrypted` text COLLATE utf8mb4_unicode_ci,
  `auto_attivazione_pagamento` tinyint(1) NOT NULL DEFAULT '1',
  `valuta` varchar(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'EUR',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `rimborsi_online` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pg_assoc` (`associazione_id`),
  CONSTRAINT `payment_gateway_settings_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `periodi_corso`;
CREATE TABLE `periodi_corso` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `corso_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data_inizio` date NOT NULL,
  `data_fine` date NOT NULL,
  `prezzo` decimal(10,2) NOT NULL DEFAULT '0.00',
  `posti` smallint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `periodi_corso_corso_id_data_inizio_index` (`corso_id`,`data_inizio`),
  KEY `periodi_corso_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `periodi_corso_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `periodi_corso_corso_id_foreign` FOREIGN KEY (`corso_id`) REFERENCES `corsi` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `permissions`;
CREATE TABLE `permissions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `guard_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `permissions_name_guard_name_unique` (`name`,`guard_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `personal_access_tokens`;
CREATE TABLE `personal_access_tokens` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tokenable_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tokenable_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `abilities` text COLLATE utf8mb4_unicode_ci,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `personal_access_tokens_token_unique` (`token`),
  KEY `personal_access_tokens_tokenable_type_tokenable_id_index` (`tokenable_type`,`tokenable_id`),
  KEY `personal_access_tokens_expires_at_index` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `piani_abbonamento`;
CREATE TABLE `piani_abbonamento` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `corso_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `durata_mesi` tinyint unsigned DEFAULT NULL,
  `ingressi` smallint unsigned DEFAULT NULL,
  `validita_giorni` smallint unsigned DEFAULT NULL,
  `prezzo` decimal(10,2) NOT NULL DEFAULT '0.00',
  `rate` tinyint unsigned DEFAULT NULL,
  `rate_ogni_mesi` tinyint unsigned DEFAULT NULL,
  `rate_scelte` json DEFAULT NULL,
  `fatturazione` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `natura` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `piani_abbonamento_associazione_id_attivo_index` (`associazione_id`,`attivo`),
  KEY `piani_abbonamento_corso_id_index` (`corso_id`),
  CONSTRAINT `piani_abbonamento_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `piani_abbonamento_corso_id_foreign` FOREIGN KEY (`corso_id`) REFERENCES `corsi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `polizze_volontari`;
CREATE TABLE `polizze_volontari` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `compagnia` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'collettiva',
  `copertura` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'tutti',
  `persone` smallint unsigned DEFAULT NULL,
  `dal` date NOT NULL,
  `al` date NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `giorni_denuncia` smallint unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `polizze_volontari_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `polizze_volontari_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `pratiche_registri`;
CREATE TABLE `pratiche_registri` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `evento_il` date NOT NULL,
  `documenti` json DEFAULT NULL,
  `inviata_il` date DEFAULT NULL,
  `numero_pratica` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `conclusa_il` date DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pratiche_registri_associazione_id_tipo_index` (`associazione_id`,`tipo`),
  CONSTRAINT `pratiche_registri_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `preferenze_riepilogo`;
CREATE TABLE `preferenze_riepilogo` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `giorno` tinyint unsigned DEFAULT NULL,
  `settimana` int unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `preferenze_riepilogo_associazione_id_utente_id_unique` (`associazione_id`,`utente_id`),
  KEY `preferenze_riepilogo_utente_id_foreign` (`utente_id`),
  CONSTRAINT `preferenze_riepilogo_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `preferenze_riepilogo_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `prenotazione_partecipanti`;
CREATE TABLE `prenotazione_partecipanti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prenotazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `posto` tinyint unsigned NOT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cognome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_nascita` date DEFAULT NULL,
  `tariffa` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `emergenza_nome` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `emergenza_telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `prenotazione_partecipanti_associazione_id_foreign` (`associazione_id`),
  KEY `prenotazione_partecipanti_prenotazione_id_foreign` (`prenotazione_id`),
  CONSTRAINT `prenotazione_partecipanti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `prenotazione_partecipanti_prenotazione_id_foreign` FOREIGN KEY (`prenotazione_id`) REFERENCES `prenotazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `prenotazione_righe`;
CREATE TABLE `prenotazione_righe` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prenotazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tariffa_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prezzo` decimal(10,2) NOT NULL,
  `quantita` int unsigned NOT NULL,
  `extra` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `prenotazione_righe_associazione_id_foreign` (`associazione_id`),
  KEY `prenotazione_righe_prenotazione_id_foreign` (`prenotazione_id`),
  KEY `prenotazione_righe_tariffa_id_foreign` (`tariffa_id`),
  CONSTRAINT `prenotazione_righe_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `prenotazione_righe_prenotazione_id_foreign` FOREIGN KEY (`prenotazione_id`) REFERENCES `prenotazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `prenotazione_righe_tariffa_id_foreign` FOREIGN KEY (`tariffa_id`) REFERENCES `tariffe_evento` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `prenotazioni`;
CREATE TABLE `prenotazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `qr_token` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `posti` tinyint unsigned NOT NULL DEFAULT '1',
  `prezzo_unitario` decimal(10,2) NOT NULL DEFAULT '0.00',
  `importo_totale` decimal(10,2) NOT NULL DEFAULT '0.00',
  `gateway` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gateway_transaction_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pagata_at` datetime DEFAULT NULL,
  `scadenza_pagamento_at` datetime DEFAULT NULL,
  `approvata_at` datetime DEFAULT NULL,
  `approvata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `motivo_rifiuto` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `promossa_at` datetime DEFAULT NULL,
  `annullata_at` datetime DEFAULT NULL,
  `motivo_annullamento` text COLLATE utf8mb4_unicode_ci,
  `checkin_at` datetime DEFAULT NULL,
  `posti_entrati` tinyint unsigned NOT NULL DEFAULT '0',
  `checkin_origine` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `checkin_utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `socio_tutelato_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pagata_da_account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rinvio_risposta` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rinvio_risposta_at` datetime DEFAULT NULL,
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `presa_visione` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `prenotazioni_associazione_id_codice_unique` (`associazione_id`,`codice`),
  UNIQUE KEY `prenotazioni_qr_token_unique` (`qr_token`),
  KEY `prenotazioni_evento_id_stato_index` (`evento_id`,`stato`),
  KEY `prenotazioni_account_id_created_at_index` (`account_id`,`created_at`),
  KEY `prenotazioni_stato_scadenza_pagamento_at_index` (`stato`,`scadenza_pagamento_at`),
  KEY `prenotazioni_checkin_utente_id_foreign` (`checkin_utente_id`),
  KEY `prenotazioni_associazione_id_index` (`associazione_id`),
  KEY `prenotazioni_approvata_da_foreign` (`approvata_da`),
  KEY `prenotazioni_socio_tutelato_id_index` (`socio_tutelato_id`),
  KEY `prenotazioni_pagata_da_account_id_index` (`pagata_da_account_id`),
  CONSTRAINT `prenotazioni_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `prenotazioni_approvata_da_foreign` FOREIGN KEY (`approvata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `prenotazioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `prenotazioni_checkin_utente_id_foreign` FOREIGN KEY (`checkin_utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `prenotazioni_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `prenotazioni_spazi`;
CREATE TABLE `prenotazioni_spazi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `spazio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dal` datetime NOT NULL,
  `al` datetime NOT NULL,
  `richiedente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'confermata',
  `importo` decimal(8,2) DEFAULT NULL,
  `quota_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `paga_entro` datetime DEFAULT NULL,
  `promemoria_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_prenotazioni_spazi_periodo` (`spazio_id`,`dal`,`al`),
  KEY `prenotazioni_spazi_richiedente_id_foreign` (`richiedente_id`),
  KEY `prenotazioni_spazi_associazione_id_index` (`associazione_id`),
  KEY `prenotazioni_spazi_socio_id_foreign` (`socio_id`),
  KEY `prenotazioni_spazi_quota_id_foreign` (`quota_id`),
  KEY `prenotazioni_spazi_paga_entro_index` (`paga_entro`),
  CONSTRAINT `prenotazioni_spazi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `prenotazioni_spazi_quota_id_foreign` FOREIGN KEY (`quota_id`) REFERENCES `quote` (`id`) ON DELETE SET NULL,
  CONSTRAINT `prenotazioni_spazi_richiedente_id_foreign` FOREIGN KEY (`richiedente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `prenotazioni_spazi_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL,
  CONSTRAINT `prenotazioni_spazi_spazio_id_foreign` FOREIGN KEY (`spazio_id`) REFERENCES `spazi` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `prese_visione`;
CREATE TABLE `prese_visione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `versione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `confermata_da` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `modo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `registrata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `confermata_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `prese_visione_versione_id_socio_id_unique` (`versione_id`,`socio_id`),
  KEY `prese_visione_associazione_id_foreign` (`associazione_id`),
  KEY `prese_visione_socio_id_foreign` (`socio_id`),
  KEY `prese_visione_account_id_foreign` (`account_id`),
  KEY `prese_visione_registrata_da_foreign` (`registrata_da`),
  CONSTRAINT `prese_visione_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `prese_visione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `prese_visione_registrata_da_foreign` FOREIGN KEY (`registrata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `prese_visione_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `prese_visione_versione_id_foreign` FOREIGN KEY (`versione_id`) REFERENCES `versioni_testo` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `presenze_sede`;
CREATE TABLE `presenze_sede` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `metodo` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome_ospite` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `motivo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `entrata_at` datetime NOT NULL,
  `registrata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `anonimizzata_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `presenze_sede_associazione_id_entrata_at_index` (`associazione_id`,`entrata_at`),
  KEY `presenze_sede_socio_id_entrata_at_index` (`socio_id`,`entrata_at`),
  KEY `presenze_sede_sede_id_foreign` (`sede_id`),
  KEY `presenze_sede_registrata_da_foreign` (`registrata_da`),
  KEY `presenze_sede_anonimizzata_at_entrata_at_index` (`anonimizzata_at`,`entrata_at`),
  CONSTRAINT `presenze_sede_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `presenze_sede_registrata_da_foreign` FOREIGN KEY (`registrata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `presenze_sede_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `presenze_sede_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `prestiti_attrezzature`;
CREATE TABLE `prestiti_attrezzature` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attrezzatura_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `quantita` int unsigned NOT NULL DEFAULT '1',
  `dal` date NOT NULL,
  `restituzione_prevista` date NOT NULL,
  `restituito_at` datetime DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `proroghe_socio` tinyint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_prestiti_attrezzatura_attivi` (`attrezzatura_id`,`restituito_at`),
  KEY `idx_prestiti_socio_data` (`socio_id`,`dal`),
  KEY `prestiti_attrezzature_associazione_id_index` (`associazione_id`),
  CONSTRAINT `prestiti_attrezzature_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `prestiti_attrezzature_attrezzatura_id_foreign` FOREIGN KEY (`attrezzatura_id`) REFERENCES `attrezzature` (`id`) ON DELETE CASCADE,
  CONSTRAINT `prestiti_attrezzature_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `progetti`;
CREATE TABLE `progetti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `dal` date DEFAULT NULL,
  `al` date DEFAULT NULL,
  `responsabile_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'bozza',
  `budget` decimal(10,2) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_progetti_assoc_stato` (`associazione_id`,`stato`),
  KEY `progetti_responsabile_id_foreign` (`responsabile_id`),
  KEY `progetti_associazione_id_index` (`associazione_id`),
  CONSTRAINT `progetti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `progetti_responsabile_id_foreign` FOREIGN KEY (`responsabile_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `progetti_indicatori`;
CREATE TABLE `progetti_indicatori` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `progetto_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `unita` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `valore_previsto` decimal(12,2) DEFAULT NULL,
  `pubblico` tinyint(1) NOT NULL DEFAULT '0',
  `ordine` smallint unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `progetti_indicatori_associazione_id_foreign` (`associazione_id`),
  KEY `progetti_indicatori_progetto_id_foreign` (`progetto_id`),
  CONSTRAINT `progetti_indicatori_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `progetti_indicatori_progetto_id_foreign` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `progetti_rilevazioni`;
CREATE TABLE `progetti_rilevazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `indicatore_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` date NOT NULL,
  `valore` decimal(12,2) NOT NULL,
  `nota` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `progetti_rilevazioni_associazione_id_foreign` (`associazione_id`),
  KEY `progetti_rilevazioni_indicatore_id_foreign` (`indicatore_id`),
  CONSTRAINT `progetti_rilevazioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `progetti_rilevazioni_indicatore_id_foreign` FOREIGN KEY (`indicatore_id`) REFERENCES `progetti_indicatori` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `promemoria_inviati`;
CREATE TABLE `promemoria_inviati` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tessera_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `riferimento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `step` int unsigned NOT NULL,
  `inviato_at` datetime NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_promemoria_socio_tessera_tipo_step` (`socio_id`,`tessera_id`,`tipo`,`step`),
  KEY `idx_promemoria_assoc_tipo_data` (`associazione_id`,`tipo`,`inviato_at`),
  KEY `promemoria_inviati_tessera_id_foreign` (`tessera_id`),
  KEY `promemoria_inviati_associazione_id_index` (`associazione_id`),
  KEY `idx_promemoria_assoc_tipo_rif` (`associazione_id`,`tipo`,`riferimento_id`),
  CONSTRAINT `promemoria_inviati_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `promemoria_inviati_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `promemoria_inviati_tessera_id_foreign` FOREIGN KEY (`tessera_id`) REFERENCES `tessere` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `proposte`;
CREATE TABLE `proposte` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `testo` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `categoria` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `destinatario` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_revisione',
  `motivazione` text COLLATE utf8mb4_unicode_ci,
  `riunione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `punto_indice` smallint unsigned DEFAULT NULL,
  `pubblicata_at` datetime DEFAULT NULL,
  `soglia_raggiunta_at` datetime DEFAULT NULL,
  `esito_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_proposte_assoc_stato` (`associazione_id`,`stato`),
  KEY `proposte_socio_id_foreign` (`socio_id`),
  KEY `proposte_riunione_id_foreign` (`riunione_id`),
  KEY `proposte_associazione_id_index` (`associazione_id`),
  CONSTRAINT `proposte_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `proposte_riunione_id_foreign` FOREIGN KEY (`riunione_id`) REFERENCES `riunioni` (`id`) ON DELETE SET NULL,
  CONSTRAINT `proposte_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `proposte_movimento`;
CREATE TABLE `proposte_movimento` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ricorrente_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` date NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'da_registrare',
  `movimento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_proposte_movimento_data` (`ricorrente_id`,`data`),
  KEY `proposte_movimento_movimento_id_foreign` (`movimento_id`),
  KEY `idx_proposte_movimento_stato` (`associazione_id`,`stato`,`data`),
  CONSTRAINT `proposte_movimento_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `proposte_movimento_movimento_id_foreign` FOREIGN KEY (`movimento_id`) REFERENCES `movimenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `proposte_movimento_ricorrente_id_foreign` FOREIGN KEY (`ricorrente_id`) REFERENCES `movimenti_ricorrenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `proposte_ore`;
CREATE TABLE `proposte_ore` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `istruttore_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `corso_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data` date NOT NULL,
  `ore` decimal(5,2) NOT NULL,
  `note` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_attesa',
  `motivo` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `valutata_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `proposte_ore_associazione_id_foreign` (`associazione_id`),
  KEY `proposte_ore_istruttore_id_foreign` (`istruttore_id`),
  KEY `proposte_ore_corso_id_foreign` (`corso_id`),
  CONSTRAINT `proposte_ore_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `proposte_ore_corso_id_foreign` FOREIGN KEY (`corso_id`) REFERENCES `corsi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `proposte_ore_istruttore_id_foreign` FOREIGN KEY (`istruttore_id`) REFERENCES `istruttori` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `protocollo`;
CREATE TABLE `protocollo` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno` smallint unsigned NOT NULL,
  `numero` int unsigned NOT NULL,
  `verso` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mezzo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` date NOT NULL,
  `corrispondente` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `oggetto` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `riferimento` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `annullata_il` timestamp NULL DEFAULT NULL,
  `motivo_annullo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `registrata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `precedente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `progetto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `scadenza_il` date DEFAULT NULL,
  `evasa_il` datetime DEFAULT NULL,
  `identificativo_messaggio` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `promemoria_inviato_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `protocollo_associazione_id_anno_numero_unique` (`associazione_id`,`anno`,`numero`),
  KEY `protocollo_registrata_da_foreign` (`registrata_da`),
  KEY `protocollo_precedente_id_foreign` (`precedente_id`),
  KEY `protocollo_progetto_id_foreign` (`progetto_id`),
  CONSTRAINT `protocollo_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `protocollo_precedente_id_foreign` FOREIGN KEY (`precedente_id`) REFERENCES `protocollo` (`id`) ON DELETE SET NULL,
  CONSTRAINT `protocollo_progetto_id_foreign` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `protocollo_registrata_da_foreign` FOREIGN KEY (`registrata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `quote`;
CREATE TABLE `quote` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno` int NOT NULL,
  `importo` decimal(10,2) NOT NULL,
  `data_scadenza` date NOT NULL,
  `data_pagamento` date DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Da Pagare',
  `tipo` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `categoria` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'associativa',
  `riferimento_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `riferimento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `natura` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `aliquota_iva` decimal(5,2) DEFAULT NULL,
  `pagante_nome` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pagante_codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `metodo_pagamento` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gateway` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gateway_transaction_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_token` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payment_token_expires` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `pagata_da_account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice_pagamento` varchar(8) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `importo_pieno` decimal(10,2) DEFAULT NULL,
  `riduzione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `riduzione_motivo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `riduzioni_automatiche` tinyint(1) NOT NULL DEFAULT '0',
  `preavviso_decadenza_il` date DEFAULT NULL,
  `preavviso_decadenza_entro` date DEFAULT NULL,
  `annullata_at` datetime DEFAULT NULL,
  `annullata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `motivo_annullamento` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `quote_codice_pagamento_unique` (`associazione_id`,`codice_pagamento`),
  KEY `quote_socio_id_index` (`socio_id`),
  KEY `quote_associazione_id_index` (`associazione_id`),
  KEY `quote_payment_token_index` (`payment_token`),
  KEY `quote_associazione_id_categoria_index` (`associazione_id`,`categoria`),
  KEY `quote_riferimento_type_riferimento_id_index` (`riferimento_type`,`riferimento_id`),
  KEY `quote_pagata_da_account_id_index` (`pagata_da_account_id`),
  KEY `quote_riduzione_id_foreign` (`riduzione_id`),
  CONSTRAINT `quote_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `quote_riduzione_id_foreign` FOREIGN KEY (`riduzione_id`) REFERENCES `riduzioni_quota` (`id`) ON DELETE SET NULL,
  CONSTRAINT `quote_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `raccolte_fondi`;
CREATE TABLE `raccolte_fondi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dal` date NOT NULL,
  `al` date NOT NULL,
  `luogo` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `relazione` text COLLATE utf8mb4_unicode_ci,
  `depositata_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `pubblica` tinyint(1) NOT NULL DEFAULT '0',
  `testo` text COLLATE utf8mb4_unicode_ci,
  `obiettivo` decimal(10,2) DEFAULT NULL,
  `telegram_inviato_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `raccolte_fondi_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `raccolte_fondi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `registri_archiviati`;
CREATE TABLE `registri_archiviati` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno` smallint unsigned DEFAULT NULL,
  `lotto` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `parte` smallint unsigned NOT NULL DEFAULT '1',
  `parti` smallint unsigned NOT NULL DEFAULT '1',
  `righe` int unsigned NOT NULL DEFAULT '0',
  `contenuto` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `archiviato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `registri_archiviati_archiviato_da_foreign` (`archiviato_da`),
  KEY `idx_registri_archiviati_tipo` (`associazione_id`,`tipo`,`anno`),
  CONSTRAINT `registri_archiviati_archiviato_da_foreign` FOREIGN KEY (`archiviato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `registri_archiviati_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `registro_volontari`;
CREATE TABLE `registro_volontari` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero` int unsigned NOT NULL,
  `sezione` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'stabile',
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cognome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nato_a` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nato_il` date DEFAULT NULL,
  `residenza` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `iniziato_il` date NOT NULL,
  `cessato_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `registro_volontari_associazione_id_numero_unique` (`associazione_id`,`numero`),
  KEY `registro_volontari_socio_id_foreign` (`socio_id`),
  CONSTRAINT `registro_volontari_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `registro_volontari_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `regole_conservazione`;
CREATE TABLE `regole_conservazione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `categoria` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mesi` smallint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `regole_conservazione_associazione_id_categoria_unique` (`associazione_id`,`categoria`),
  CONSTRAINT `regole_conservazione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `rendiconti_cassa`;
CREATE TABLE `rendiconti_cassa` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno` smallint unsigned NOT NULL,
  `saldo_cassa` decimal(12,2) DEFAULT NULL,
  `saldo_banca` decimal(12,2) DEFAULT NULL,
  `annotazioni` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `totale_attivo` decimal(12,2) DEFAULT NULL,
  `dipendenti_medi` decimal(6,2) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rendiconti_cassa_anno` (`associazione_id`,`anno`),
  CONSTRAINT `rendiconti_cassa_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `responsabili_safeguarding`;
CREATE TABLE `responsabili_safeguarding` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nominato_il` date NOT NULL,
  `cessato_il` date DEFAULT NULL,
  `casellario_il` date DEFAULT NULL,
  `comunicato_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `responsabili_safeguarding_associazione_id_foreign` (`associazione_id`),
  KEY `responsabili_safeguarding_utente_id_foreign` (`utente_id`),
  CONSTRAINT `responsabili_safeguarding_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `responsabili_safeguarding_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `revisioni_inventario`;
CREATE TABLE `revisioni_inventario` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `filtro_categoria` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `filtro_spazio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `filtro_ubicazione` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'aperta',
  `aperta_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `chiusa_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `chiusa_at` timestamp NULL DEFAULT NULL,
  `esito_mancanti` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `revisioni_inventario_sede_id_foreign` (`sede_id`),
  KEY `revisioni_inventario_filtro_spazio_id_foreign` (`filtro_spazio_id`),
  KEY `revisioni_inventario_aperta_da_foreign` (`aperta_da`),
  KEY `revisioni_inventario_chiusa_da_foreign` (`chiusa_da`),
  KEY `revisioni_inventario_associazione_id_index` (`associazione_id`),
  CONSTRAINT `revisioni_inventario_aperta_da_foreign` FOREIGN KEY (`aperta_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `revisioni_inventario_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `revisioni_inventario_chiusa_da_foreign` FOREIGN KEY (`chiusa_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `revisioni_inventario_filtro_spazio_id_foreign` FOREIGN KEY (`filtro_spazio_id`) REFERENCES `spazi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `revisioni_inventario_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `revisioni_inventario_letture`;
CREATE TABLE `revisioni_inventario_letture` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `revisione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `riga_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attrezzatura_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `esito` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sorgente` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `spazio_rilevato_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_revisioni_letture_esito` (`revisione_id`,`esito`),
  KEY `revisioni_inventario_letture_riga_id_foreign` (`riga_id`),
  KEY `revisioni_inventario_letture_attrezzatura_id_foreign` (`attrezzatura_id`),
  KEY `revisioni_inventario_letture_spazio_rilevato_id_foreign` (`spazio_rilevato_id`),
  KEY `revisioni_inventario_letture_utente_id_foreign` (`utente_id`),
  KEY `revisioni_inventario_letture_associazione_id_index` (`associazione_id`),
  CONSTRAINT `revisioni_inventario_letture_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `revisioni_inventario_letture_attrezzatura_id_foreign` FOREIGN KEY (`attrezzatura_id`) REFERENCES `attrezzature` (`id`) ON DELETE SET NULL,
  CONSTRAINT `revisioni_inventario_letture_revisione_id_foreign` FOREIGN KEY (`revisione_id`) REFERENCES `revisioni_inventario` (`id`) ON DELETE CASCADE,
  CONSTRAINT `revisioni_inventario_letture_riga_id_foreign` FOREIGN KEY (`riga_id`) REFERENCES `revisioni_inventario_righe` (`id`) ON DELETE SET NULL,
  CONSTRAINT `revisioni_inventario_letture_spazio_rilevato_id_foreign` FOREIGN KEY (`spazio_rilevato_id`) REFERENCES `spazi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `revisioni_inventario_letture_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `revisioni_inventario_righe`;
CREATE TABLE `revisioni_inventario_righe` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `revisione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attrezzatura_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `codice_inventario` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `categoria` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `spazio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `spazio_nome` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ubicazione` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attese` int unsigned NOT NULL DEFAULT '0',
  `in_prestito` int unsigned NOT NULL DEFAULT '0',
  `trovate` int unsigned NOT NULL DEFAULT '0',
  `fuori_posto` int unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_revisioni_righe_attrezzatura` (`revisione_id`,`attrezzatura_id`),
  KEY `idx_revisioni_righe_codice` (`revisione_id`,`codice_inventario`),
  KEY `revisioni_inventario_righe_attrezzatura_id_foreign` (`attrezzatura_id`),
  KEY `revisioni_inventario_righe_associazione_id_index` (`associazione_id`),
  CONSTRAINT `revisioni_inventario_righe_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `revisioni_inventario_righe_attrezzatura_id_foreign` FOREIGN KEY (`attrezzatura_id`) REFERENCES `attrezzature` (`id`) ON DELETE SET NULL,
  CONSTRAINT `revisioni_inventario_righe_revisione_id_foreign` FOREIGN KEY (`revisione_id`) REFERENCES `revisioni_inventario` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `ricevuta_counters`;
CREATE TABLE `ricevuta_counters` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno` int NOT NULL,
  `ultimo_numero` int unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ricevuta_counters_associazione_id_anno_unique` (`associazione_id`,`anno`),
  CONSTRAINT `ricevuta_counters_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `ricevute`;
CREATE TABLE `ricevute` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `quota_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `prenotazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `numero` int NOT NULL,
  `anno` int NOT NULL,
  `anno_riferimento` varchar(9) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `importo` decimal(10,2) NOT NULL,
  `emessa_at` datetime NOT NULL,
  `intestatario_nome` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `intestatario_cognome` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `intestatario_codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `numero_socio` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo_quota` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `metodo_pagamento` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_pagamento` date DEFAULT NULL,
  `riferimento_transazione` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `natura` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `aliquota_iva` decimal(5,2) DEFAULT NULL,
  `imponibile` decimal(10,2) DEFAULT NULL,
  `imposta` decimal(10,2) DEFAULT NULL,
  `nota_fiscale` text COLLATE utf8mb4_unicode_ci,
  `detrazione_in_attesa` text COLLATE utf8mb4_unicode_ci,
  `piede` text COLLATE utf8mb4_unicode_ci,
  `pagante_nome` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pagante_codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `pagamento_prenotazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `donazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ricevute_assoc_anno_numero` (`associazione_id`,`anno`,`numero`),
  UNIQUE KEY `ricevute_quota_id_unique` (`quota_id`),
  UNIQUE KEY `ricevute_prenotazione_id_unique` (`prenotazione_id`),
  UNIQUE KEY `ricevute_pagamento_prenotazione_id_unique` (`pagamento_prenotazione_id`),
  UNIQUE KEY `ricevute_donazione_id_unique` (`donazione_id`),
  KEY `ricevute_associazione_id_index` (`associazione_id`),
  KEY `ricevute_socio_id_index` (`socio_id`),
  CONSTRAINT `ricevute_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ricevute_donazione_id_foreign` FOREIGN KEY (`donazione_id`) REFERENCES `donazioni` (`id`) ON DELETE SET NULL,
  CONSTRAINT `ricevute_pagamento_prenotazione_id_foreign` FOREIGN KEY (`pagamento_prenotazione_id`) REFERENCES `pagamenti_prenotazione` (`id`) ON DELETE SET NULL,
  CONSTRAINT `ricevute_prenotazione_id_foreign` FOREIGN KEY (`prenotazione_id`) REFERENCES `prenotazioni` (`id`) ON DELETE SET NULL,
  CONSTRAINT `ricevute_quota_id_foreign` FOREIGN KEY (`quota_id`) REFERENCES `quote` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `richieste_consultazione`;
CREATE TABLE `richieste_consultazione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `da_tutore` tinyint(1) NOT NULL DEFAULT '0',
  `richiedente` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `libro` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dettagli` text COLLATE utf8mb4_unicode_ci,
  `entro_il` date DEFAULT NULL,
  `esito` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `risposta` text COLLATE utf8mb4_unicode_ci,
  `appuntamento_il` datetime DEFAULT NULL,
  `verbale_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `copia_scade_il` datetime DEFAULT NULL,
  `chiusa_il` datetime DEFAULT NULL,
  `gestita_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `richieste_consultazione_associazione_id_foreign` (`associazione_id`),
  KEY `richieste_consultazione_socio_id_foreign` (`socio_id`),
  KEY `richieste_consultazione_account_id_foreign` (`account_id`),
  KEY `richieste_consultazione_verbale_id_foreign` (`verbale_id`),
  KEY `richieste_consultazione_gestita_da_foreign` (`gestita_da`),
  CONSTRAINT `richieste_consultazione_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_consultazione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_consultazione_gestita_da_foreign` FOREIGN KEY (`gestita_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_consultazione_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_consultazione_verbale_id_foreign` FOREIGN KEY (`verbale_id`) REFERENCES `verbali` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `richieste_firma`;
CREATE TABLE `richieste_firma` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `testo` text COLLATE utf8mb4_unicode_ci,
  `impronta` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scade_il` date NOT NULL,
  `creata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `richieste_firma_associazione_id_foreign` (`associazione_id`),
  KEY `richieste_firma_creata_da_foreign` (`creata_da`),
  CONSTRAINT `richieste_firma_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_firma_creata_da_foreign` FOREIGN KEY (`creata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `richieste_interessati`;
CREATE TABLE `richieste_interessati` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `richiedente` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contatto` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dettagli` text COLLATE utf8mb4_unicode_ci,
  `ricevuta_il` date NOT NULL,
  `prorogata_il` date DEFAULT NULL,
  `proroga_motivo` varchar(1000) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `chiusa_il` date DEFAULT NULL,
  `esito` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `risposta` text COLLATE utf8mb4_unicode_ci,
  `limitazione_finita_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `richieste_interessati_associazione_id_foreign` (`associazione_id`),
  KEY `richieste_interessati_socio_id_foreign` (`socio_id`),
  CONSTRAINT `richieste_interessati_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_interessati_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `richieste_iscrizione`;
CREATE TABLE `richieste_iscrizione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_attesa',
  `dati_form` json NOT NULL,
  `motivo_rifiuto` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gestita_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gestita_at` datetime DEFAULT NULL,
  `delibera_numero` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delibera_data` date DEFAULT NULL,
  `referral_codice` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `ricorso_entro` date DEFAULT NULL,
  `ricorso_chiesto_il` datetime DEFAULT NULL,
  `ricorso_motivi` text COLLATE utf8mb4_unicode_ci,
  `ricorso_riunione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ricorso_esito` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ricorso_deciso_il` date DEFAULT NULL,
  `presentata_il` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `richieste_iscrizione_associazione_id_stato_index` (`associazione_id`,`stato`),
  KEY `richieste_iscrizione_account_id_stato_index` (`account_id`,`stato`),
  KEY `richieste_iscrizione_socio_id_foreign` (`socio_id`),
  KEY `richieste_iscrizione_gestita_da_foreign` (`gestita_da`),
  KEY `richieste_iscrizione_referral_codice_index` (`referral_codice`),
  KEY `richieste_iscrizione_ricorso_riunione_id_foreign` (`ricorso_riunione_id`),
  CONSTRAINT `richieste_iscrizione_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_iscrizione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_iscrizione_gestita_da_foreign` FOREIGN KEY (`gestita_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_iscrizione_ricorso_riunione_id_foreign` FOREIGN KEY (`ricorso_riunione_id`) REFERENCES `riunioni` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_iscrizione_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `richieste_modifica_dati`;
CREATE TABLE `richieste_modifica_dati` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `proposte` json NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_attesa',
  `origine_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `origine_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gestita_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gestita_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `richieste_modifica_dati_origine_type_origine_id_index` (`origine_type`,`origine_id`),
  KEY `idx_richieste_modifica_stato` (`associazione_id`,`stato`),
  KEY `richieste_modifica_dati_socio_id_foreign` (`socio_id`),
  KEY `richieste_modifica_dati_gestita_da_foreign` (`gestita_da`),
  KEY `richieste_modifica_dati_associazione_id_index` (`associazione_id`),
  CONSTRAINT `richieste_modifica_dati_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_modifica_dati_gestita_da_foreign` FOREIGN KEY (`gestita_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_modifica_dati_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `richieste_prestito`;
CREATE TABLE `richieste_prestito` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attrezzatura_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `da_tutore` tinyint(1) NOT NULL DEFAULT '0',
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'attesa',
  `nota` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `risposta` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `chiusa_il` datetime DEFAULT NULL,
  `prestito_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `richieste_prestito_attrezzatura_id_foreign` (`attrezzatura_id`),
  KEY `richieste_prestito_socio_id_foreign` (`socio_id`),
  KEY `richieste_prestito_account_id_foreign` (`account_id`),
  KEY `richieste_prestito_prestito_id_foreign` (`prestito_id`),
  KEY `idx_richieste_prestito_stato` (`associazione_id`,`stato`),
  CONSTRAINT `richieste_prestito_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_prestito_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_prestito_attrezzatura_id_foreign` FOREIGN KEY (`attrezzatura_id`) REFERENCES `attrezzature` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_prestito_prestito_id_foreign` FOREIGN KEY (`prestito_id`) REFERENCES `prestiti_attrezzature` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_prestito_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `richieste_recesso`;
CREATE TABLE `richieste_recesso` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `da_tutore` tinyint(1) NOT NULL DEFAULT '0',
  `richiedente` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `motivo` text COLLATE utf8mb4_unicode_ci,
  `confermata_at` datetime DEFAULT NULL,
  `ritirata_at` datetime DEFAULT NULL,
  `ritirata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `registrata_at` datetime DEFAULT NULL,
  `cessazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `richieste_recesso_associazione_id_foreign` (`associazione_id`),
  KEY `richieste_recesso_socio_id_foreign` (`socio_id`),
  KEY `richieste_recesso_account_id_foreign` (`account_id`),
  KEY `richieste_recesso_ritirata_da_foreign` (`ritirata_da`),
  KEY `richieste_recesso_cessazione_id_foreign` (`cessazione_id`),
  CONSTRAINT `richieste_recesso_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_recesso_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_recesso_cessazione_id_foreign` FOREIGN KEY (`cessazione_id`) REFERENCES `cessazioni` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_recesso_ritirata_da_foreign` FOREIGN KEY (`ritirata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_recesso_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `richieste_registrazione`;
CREATE TABLE `richieste_registrazione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_attesa',
  `nome` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `partita_iva` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telefono` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `citta` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `provincia` varchar(2) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `numero_soci_stimato` int unsigned DEFAULT NULL,
  `messaggio` text COLLATE utf8mb4_unicode_ci,
  `admin_nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `admin_cognome` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `admin_email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `admin_password_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `privacy_accettata_at` timestamp NULL DEFAULT NULL,
  `email_verificata_at` timestamp NULL DEFAULT NULL,
  `motivo_rifiuto` varchar(1000) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gestita_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gestita_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `richieste_registrazione_gestita_da_foreign` (`gestita_da`),
  KEY `richieste_registrazione_stato_index` (`stato`),
  KEY `richieste_registrazione_associazione_id_index` (`associazione_id`),
  CONSTRAINT `richieste_registrazione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_registrazione_gestita_da_foreign` FOREIGN KEY (`gestita_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `richieste_segreteria`;
CREATE TABLE `richieste_segreteria` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `da_tutore` tinyint(1) NOT NULL DEFAULT '0',
  `richiedente` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `argomento` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `oggetto` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'nuova',
  `da_rispondere` tinyint(1) NOT NULL DEFAULT '1',
  `assegnata_a` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ultimo_messaggio_il` datetime NOT NULL,
  `chiusa_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `richieste_segreteria_socio_id_foreign` (`socio_id`),
  KEY `richieste_segreteria_account_id_foreign` (`account_id`),
  KEY `richieste_segreteria_assegnata_a_foreign` (`assegnata_a`),
  KEY `idx_richieste_segreteria_stato` (`associazione_id`,`stato`),
  CONSTRAINT `richieste_segreteria_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_segreteria_assegnata_a_foreign` FOREIGN KEY (`assegnata_a`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `richieste_segreteria_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_segreteria_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `richieste_segreteria_messaggi`;
CREATE TABLE `richieste_segreteria_messaggi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `richiesta_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dalla_segreteria` tinyint(1) NOT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `autore` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `testo` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `richieste_segreteria_messaggi_associazione_id_foreign` (`associazione_id`),
  KEY `richieste_segreteria_messaggi_richiesta_id_foreign` (`richiesta_id`),
  KEY `richieste_segreteria_messaggi_utente_id_foreign` (`utente_id`),
  CONSTRAINT `richieste_segreteria_messaggi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_segreteria_messaggi_richiesta_id_foreign` FOREIGN KEY (`richiesta_id`) REFERENCES `richieste_segreteria` (`id`) ON DELETE CASCADE,
  CONSTRAINT `richieste_segreteria_messaggi_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `riduzioni_quota`;
CREATE TABLE `riduzioni_quota` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ambito` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'associativa',
  `parametri` json NOT NULL,
  `percentuale` decimal(5,2) DEFAULT NULL,
  `importo` decimal(10,2) DEFAULT NULL,
  `cumulabile` tinyint(1) NOT NULL DEFAULT '0',
  `codice` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `usi_massimi` int unsigned DEFAULT NULL,
  `dal` date DEFAULT NULL,
  `al` date DEFAULT NULL,
  `attiva` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `riduzioni_quota_codice_unique` (`associazione_id`,`codice`),
  CONSTRAINT `riduzioni_quota_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `righe_banca`;
CREATE TABLE `righe_banca` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` date NOT NULL,
  `importo` decimal(12,2) NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `impronta` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'nuova',
  `movimento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `distinta_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome_file` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `pagamento_cumulativo_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `conto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `distinta_bonifici_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `riferimento` varchar(35) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `righe_banca_associazione_id_impronta_unique` (`associazione_id`,`impronta`),
  KEY `righe_banca_movimento_id_foreign` (`movimento_id`),
  KEY `righe_banca_distinta_id_foreign` (`distinta_id`),
  KEY `righe_banca_associazione_id_stato_data_index` (`associazione_id`,`stato`,`data`),
  KEY `righe_banca_pagamento_cumulativo_id_foreign` (`pagamento_cumulativo_id`),
  KEY `righe_banca_conto_id_foreign` (`conto_id`),
  KEY `righe_banca_distinta_bonifici_id_foreign` (`distinta_bonifici_id`),
  CONSTRAINT `righe_banca_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `righe_banca_conto_id_foreign` FOREIGN KEY (`conto_id`) REFERENCES `conti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `righe_banca_distinta_bonifici_id_foreign` FOREIGN KEY (`distinta_bonifici_id`) REFERENCES `distinte_bonifici` (`id`) ON DELETE SET NULL,
  CONSTRAINT `righe_banca_distinta_id_foreign` FOREIGN KEY (`distinta_id`) REFERENCES `distinte_sepa` (`id`) ON DELETE SET NULL,
  CONSTRAINT `righe_banca_movimento_id_foreign` FOREIGN KEY (`movimento_id`) REFERENCES `movimenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `righe_banca_pagamento_cumulativo_id_foreign` FOREIGN KEY (`pagamento_cumulativo_id`) REFERENCES `pagamenti_cumulativi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `rimborsi_prenotazioni`;
CREATE TABLE `rimborsi_prenotazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prenotazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `pagamento_prenotazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `versamento_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(10,2) NOT NULL,
  `motivo` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'da_fare',
  `metodo` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rimborsato_il` date DEFAULT NULL,
  `nota` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `chiuso_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `chiuso_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `online_stato` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `online_id` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `online_chiave` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `online_avviato_at` datetime DEFAULT NULL,
  `online_illeggibile_dal` datetime DEFAULT NULL,
  `online_messaggio` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `rimborsi_prenotazioni_versamento_id_unique` (`versamento_id`),
  KEY `rimborsi_prenotazioni_sede_id_foreign` (`sede_id`),
  KEY `rimborsi_prenotazioni_evento_id_foreign` (`evento_id`),
  KEY `rimborsi_prenotazioni_prenotazione_id_foreign` (`prenotazione_id`),
  KEY `rimborsi_prenotazioni_pagamento_prenotazione_id_foreign` (`pagamento_prenotazione_id`),
  KEY `rimborsi_prenotazioni_chiuso_da_foreign` (`chiuso_da`),
  KEY `rimborsi_prenotazioni_associazione_id_stato_index` (`associazione_id`,`stato`),
  KEY `rimborsi_prenotazioni_online_stato_index` (`online_stato`),
  CONSTRAINT `rimborsi_prenotazioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `rimborsi_prenotazioni_chiuso_da_foreign` FOREIGN KEY (`chiuso_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `rimborsi_prenotazioni_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE CASCADE,
  CONSTRAINT `rimborsi_prenotazioni_pagamento_prenotazione_id_foreign` FOREIGN KEY (`pagamento_prenotazione_id`) REFERENCES `pagamenti_prenotazione` (`id`) ON DELETE CASCADE,
  CONSTRAINT `rimborsi_prenotazioni_prenotazione_id_foreign` FOREIGN KEY (`prenotazione_id`) REFERENCES `prenotazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `rimborsi_prenotazioni_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `rimborsi_spese`;
CREATE TABLE `rimborsi_spese` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `voci` json NOT NULL,
  `totale` decimal(10,2) NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'richiesto',
  `motivazione` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `deciso_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `deciso_il` timestamp NULL DEFAULT NULL,
  `pagato_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'spese',
  `manifestazione` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_manifestazione` date DEFAULT NULL,
  `su_carta` tinyint(1) NOT NULL DEFAULT '0',
  `iban` text COLLATE utf8mb4_unicode_ci,
  `intestatario_conto` varchar(70) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `rimborsi_spese_socio_id_foreign` (`socio_id`),
  KEY `rimborsi_spese_deciso_da_foreign` (`deciso_da`),
  KEY `rimborsi_spese_associazione_id_stato_index` (`associazione_id`,`stato`),
  CONSTRAINT `rimborsi_spese_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `rimborsi_spese_deciso_da_foreign` FOREIGN KEY (`deciso_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `rimborsi_spese_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `risposte_sondaggio`;
CREATE TABLE `risposte_sondaggio` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sondaggio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `votante_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `votante_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `opzione` smallint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_risposta_sondaggio_votante` (`sondaggio_id`,`votante_type`,`votante_id`),
  KEY `risposte_sondaggio_votante_type_votante_id_index` (`votante_type`,`votante_id`),
  KEY `risposte_sondaggio_associazione_id_index` (`associazione_id`),
  CONSTRAINT `risposte_sondaggio_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `risposte_sondaggio_sondaggio_id_foreign` FOREIGN KEY (`sondaggio_id`) REFERENCES `sondaggi` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `riunioni`;
CREATE TABLE `riunioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `organo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'direttivo',
  `data_ora` datetime NOT NULL,
  `seconda_convocazione_at` datetime DEFAULT NULL,
  `quorum_prima` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `quorum_seconda` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `requisito_quota_pagata` tinyint(1) NOT NULL DEFAULT '0',
  `escludi_minorenni_voto` tinyint(1) NOT NULL DEFAULT '1',
  `max_deleghe_per_socio` tinyint unsigned NOT NULL DEFAULT '1',
  `deleghe_vietate_cariche` tinyint(1) NOT NULL DEFAULT '0',
  `voto_online` tinyint(1) NOT NULL DEFAULT '0',
  `partecipazione_remota` tinyint(1) NOT NULL DEFAULT '0',
  `aventi_diritto_at` datetime DEFAULT NULL,
  `luogo` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `spazio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `odg` json DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pianificata',
  `verbale_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `convocazione_inviata_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `url_remoto` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_riunioni_assoc_data` (`associazione_id`,`data_ora`),
  KEY `riunioni_spazio_id_foreign` (`spazio_id`),
  KEY `riunioni_verbale_id_foreign` (`verbale_id`),
  KEY `riunioni_associazione_id_index` (`associazione_id`),
  CONSTRAINT `riunioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `riunioni_spazio_id_foreign` FOREIGN KEY (`spazio_id`) REFERENCES `spazi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `riunioni_verbale_id_foreign` FOREIGN KEY (`verbale_id`) REFERENCES `verbali` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `riunioni_partecipanti`;
CREATE TABLE `riunioni_partecipanti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `riunione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `carica_ruolo` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `avente_diritto_voto` tinyint(1) NOT NULL DEFAULT '1',
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'invitato',
  `presente_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_riunioni_partecipanti_socio` (`riunione_id`,`socio_id`),
  UNIQUE KEY `uq_riunioni_partecipanti_utente` (`riunione_id`,`utente_id`),
  KEY `riunioni_partecipanti_socio_id_foreign` (`socio_id`),
  KEY `riunioni_partecipanti_utente_id_foreign` (`utente_id`),
  KEY `riunioni_partecipanti_associazione_id_index` (`associazione_id`),
  KEY `idx_riunioni_partecipanti_stato` (`riunione_id`,`stato`),
  CONSTRAINT `riunioni_partecipanti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `riunioni_partecipanti_riunione_id_foreign` FOREIGN KEY (`riunione_id`) REFERENCES `riunioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `riunioni_partecipanti_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `riunioni_partecipanti_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `role_has_permissions`;
CREATE TABLE `role_has_permissions` (
  `permission_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`permission_id`,`role_id`),
  KEY `role_has_permissions_role_id_foreign` (`role_id`),
  CONSTRAINT `role_has_permissions_permission_id_foreign` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `role_has_permissions_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `roles`;
CREATE TABLE `roles` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `guard_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `roles_name_guard_name_unique` (`name`,`guard_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `rubrica_contatti`;
CREATE TABLE `rubrica_contatti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mittente_socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `destinatario_socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `oggetto` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `segnalato_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_rubrica_contatti_mittente` (`mittente_socio_id`,`created_at`),
  KEY `rubrica_contatti_destinatario_socio_id_foreign` (`destinatario_socio_id`),
  KEY `rubrica_contatti_associazione_id_index` (`associazione_id`),
  CONSTRAINT `rubrica_contatti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `rubrica_contatti_destinatario_socio_id_foreign` FOREIGN KEY (`destinatario_socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `rubrica_contatti_mittente_socio_id_foreign` FOREIGN KEY (`mittente_socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `rubrica_schede`;
CREATE TABLE `rubrica_schede` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attiva` tinyint(1) NOT NULL DEFAULT '0',
  `campi_visibili` json DEFAULT NULL,
  `presentazione` varchar(1000) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `interessi` json DEFAULT NULL,
  `consenso_at` datetime DEFAULT NULL,
  `revocata_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `rubrica_schede_socio_id_unique` (`socio_id`),
  KEY `idx_rubrica_schede_attiva` (`associazione_id`,`attiva`),
  KEY `rubrica_schede_associazione_id_index` (`associazione_id`),
  CONSTRAINT `rubrica_schede_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `rubrica_schede_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `saved_filters`;
CREATE TABLE `saved_filters` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `scope` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'soci',
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `params_json` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_filter` (`associazione_id`,`user_id`,`scope`,`name`),
  KEY `saved_filters_user_id_index` (`user_id`),
  CONSTRAINT `saved_filters_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `saved_filters_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `scadenze`;
CREATE TABLE `scadenze` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `data_scadenza` date NOT NULL,
  `tipo_scadenza` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `priorita` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Media',
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Attiva',
  `assegnato_a` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `promemoria_giorni` int NOT NULL DEFAULT '7',
  `completata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `completata_at` timestamp NULL DEFAULT NULL,
  `promemoria_inviato_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `scadenze_associazione_id_index` (`associazione_id`),
  KEY `scadenze_assegnato_a_index` (`assegnato_a`),
  KEY `scadenze_completata_da_foreign` (`completata_da`),
  KEY `idx_scadenze_assoc_stato_data` (`associazione_id`,`stato`,`data_scadenza`),
  CONSTRAINT `scadenze_assegnato_a_foreign` FOREIGN KEY (`assegnato_a`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `scadenze_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `scadenze_completata_da_foreign` FOREIGN KEY (`completata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `scambi_turno`;
CREATE TABLE `scambi_turno` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `assegnazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sostituto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `con_assegnazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'cerca',
  `aperto` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_scambi_turno_aperto` (`assegnazione_id`,`aperto`),
  KEY `scambi_turno_associazione_id_foreign` (`associazione_id`),
  KEY `scambi_turno_sostituto_id_foreign` (`sostituto_id`),
  KEY `scambi_turno_con_assegnazione_id_foreign` (`con_assegnazione_id`),
  CONSTRAINT `scambi_turno_assegnazione_id_foreign` FOREIGN KEY (`assegnazione_id`) REFERENCES `turni_assegnazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `scambi_turno_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `scambi_turno_con_assegnazione_id_foreign` FOREIGN KEY (`con_assegnazione_id`) REFERENCES `turni_assegnazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `scambi_turno_sostituto_id_foreign` FOREIGN KEY (`sostituto_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `schede_elezione`;
CREATE TABLE `schede_elezione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `elezione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `turno` tinyint unsigned NOT NULL DEFAULT '1',
  `preferenze` json NOT NULL,
  PRIMARY KEY (`id`),
  KEY `schede_elezione_elezione_id_foreign` (`elezione_id`),
  KEY `schede_elezione_associazione_id_index` (`associazione_id`),
  CONSTRAINT `schede_elezione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `schede_elezione_elezione_id_foreign` FOREIGN KEY (`elezione_id`) REFERENCES `elezioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `schede_minore`;
CREATE TABLE `schede_minore` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dati` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `aggiornata_il` timestamp NULL DEFAULT NULL,
  `compilata_da` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `consenso_il` timestamp NULL DEFAULT NULL,
  `firmata_il` timestamp NULL DEFAULT NULL,
  `firmata_da` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `firma_ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `schede_minore_socio_id_unique` (`socio_id`),
  KEY `schede_minore_associazione_id_foreign` (`associazione_id`),
  KEY `schede_minore_aggiornata_il_index` (`aggiornata_il`),
  CONSTRAINT `schede_minore_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `schede_minore_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `sedi`;
CREATE TABLE `sedi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `indirizzo` text COLLATE utf8mb4_unicode_ci,
  `citta` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `provincia` varchar(2) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cap` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telefono` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `responsabile` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `sedi_associazione_id_index` (`associazione_id`),
  CONSTRAINT `sedi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `sedute_ammissione`;
CREATE TABLE `sedute_ammissione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `riunione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `punto_indice` smallint unsigned DEFAULT NULL,
  `delibera_numero` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delibera_data` date DEFAULT NULL,
  `favorevoli` smallint unsigned DEFAULT NULL,
  `contrari` smallint unsigned DEFAULT NULL,
  `astenuti` smallint unsigned DEFAULT NULL,
  `genera_tessera` tinyint(1) NOT NULL DEFAULT '0',
  `genera_quota` tinyint(1) NOT NULL DEFAULT '0',
  `anno_tesseramento` smallint unsigned DEFAULT NULL,
  `quota_scadenza` date DEFAULT NULL,
  `registrata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `registrata_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sedute_ammissione_riunione_id_unique` (`riunione_id`),
  KEY `sedute_ammissione_associazione_id_foreign` (`associazione_id`),
  KEY `sedute_ammissione_registrata_da_foreign` (`registrata_da`),
  CONSTRAINT `sedute_ammissione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `sedute_ammissione_registrata_da_foreign` FOREIGN KEY (`registrata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `sedute_ammissione_riunione_id_foreign` FOREIGN KEY (`riunione_id`) REFERENCES `riunioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `segnalazioni_safeguarding`;
CREATE TABLE `segnalazioni_safeguarding` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `responsabile_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `codice` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `testo` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `contatto` text COLLATE utf8mb4_unicode_ci,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'nuova',
  `risposta` longtext COLLATE utf8mb4_unicode_ci,
  `note` longtext COLLATE utf8mb4_unicode_ci,
  `chiusa_il` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `segnalazioni_safeguarding_codice_unique` (`codice`),
  KEY `segnalazioni_safeguarding_responsabile_id_foreign` (`responsabile_id`),
  KEY `segnalazioni_safeguarding_associazione_id_stato_index` (`associazione_id`,`stato`),
  CONSTRAINT `segnalazioni_safeguarding_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `segnalazioni_safeguarding_responsabile_id_foreign` FOREIGN KEY (`responsabile_id`) REFERENCES `responsabili_safeguarding` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `servizi_corso`;
CREATE TABLE `servizi_corso` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `corso_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prezzo` decimal(10,2) NOT NULL DEFAULT '0.00',
  `per_periodo` tinyint(1) NOT NULL DEFAULT '1',
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `servizi_corso_corso_id_attivo_index` (`corso_id`,`attivo`),
  KEY `servizi_corso_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `servizi_corso_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `servizi_corso_corso_id_foreign` FOREIGN KEY (`corso_id`) REFERENCES `corsi` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `sessioni_staff`;
CREATE TABLE `sessioni_staff` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dispositivo` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ricordami` tinyint(1) NOT NULL DEFAULT '0',
  `ultimo_uso_at` datetime NOT NULL,
  `chiusa_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `oidc_issuer` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `oidc_sid` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sessioni_staff_dispositivo` (`utente_id`,`dispositivo`),
  KEY `idx_sessioni_staff_uso` (`ultimo_uso_at`),
  KEY `idx_sessioni_staff_oidc` (`oidc_sid`),
  CONSTRAINT `sessioni_staff_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `sessions`;
CREATE TABLE `sessions` (
  `id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` text COLLATE utf8mb4_unicode_ci,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `last_activity` int NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sessions_user_id_index` (`user_id`),
  KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `settings`;
CREATE TABLE `settings` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `group` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `locked` tinyint(1) NOT NULL DEFAULT '0',
  `payload` json NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `settings_associazione_id_group_name_unique` (`associazione_id`,`group`,`name`),
  CONSTRAINT `settings_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `sinistri`;
CREATE TABLE `sinistri` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `polizza_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `protocollo_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `accaduto_il` datetime NOT NULL,
  `dati` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `denuncia_entro` date DEFAULT NULL,
  `denunciato_il` date DEFAULT NULL,
  `chiuso_il` date DEFAULT NULL,
  `registrato_da` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `sinistri_socio_id_foreign` (`socio_id`),
  KEY `sinistri_polizza_id_foreign` (`polizza_id`),
  KEY `sinistri_protocollo_id_foreign` (`protocollo_id`),
  KEY `sinistri_associazione_id_accaduto_il_index` (`associazione_id`,`accaduto_il`),
  CONSTRAINT `sinistri_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `sinistri_polizza_id_foreign` FOREIGN KEY (`polizza_id`) REFERENCES `polizze_volontari` (`id`) ON DELETE SET NULL,
  CONSTRAINT `sinistri_protocollo_id_foreign` FOREIGN KEY (`protocollo_id`) REFERENCES `protocollo` (`id`) ON DELETE SET NULL,
  CONSTRAINT `sinistri_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `smtp_settings`;
CREATE TABLE `smtp_settings` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `smtp_host` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `smtp_port` int NOT NULL DEFAULT '587',
  `smtp_user` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `smtp_pass_encrypted` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `smtp_encryption` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'tls',
  `from_email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `from_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `reply_to_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reply_to_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_verified` tinyint(1) NOT NULL DEFAULT '0',
  `max_per_hour` int NOT NULL DEFAULT '100',
  `auto_benvenuto` tinyint(1) NOT NULL DEFAULT '1',
  `auto_scadenza_tessera` tinyint(1) NOT NULL DEFAULT '1',
  `auto_scadenza_quota` tinyint(1) NOT NULL DEFAULT '1',
  `auto_rinnovo_tessera` tinyint(1) NOT NULL DEFAULT '0',
  `auto_pagamento_quota` tinyint(1) NOT NULL DEFAULT '0',
  `last_test_at` datetime DEFAULT NULL,
  `dkim_selettore` varchar(63) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `controllo_dominio` json DEFAULT NULL,
  `controllo_dominio_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_smtp_assoc` (`associazione_id`),
  CONSTRAINT `smtp_settings_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `soci`;
CREATE TABLE `soci` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `numero_socio` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cognome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data_nascita` date DEFAULT NULL,
  `sesso` char(1) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `luogo_nascita` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `provincia_nascita` char(2) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice_catastale_nascita` char(4) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telefono` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telefono_normalizzato` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `indirizzo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `citta` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `provincia` varchar(2) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cap` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_iscrizione` date NOT NULL,
  `stato` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Attivo',
  `qualifica` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'socio',
  `note` text COLLATE utf8mb4_unicode_ci,
  `privacy_consenso` tinyint(1) NOT NULL DEFAULT '0',
  `email_opt_out` tinyint(1) NOT NULL DEFAULT '0',
  `email_opt_out_token` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo_socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `categoria_socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nucleo_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tutore_nome` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tutore_telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tutore_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tutore_codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `disponibilita` json DEFAULT NULL,
  `volontario_attivo` tinyint(1) NOT NULL DEFAULT '0',
  `codice_referral` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password_reset_token` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password_reset_expires` datetime DEFAULT NULL,
  `rinnovo_token` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rinnovo_token_expires` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `email_errori` tinyint unsigned NOT NULL DEFAULT '0',
  `email_errore` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email_errore_il` datetime DEFAULT NULL,
  `dati_ridotti_il` datetime DEFAULT NULL,
  `cessazione_da_registrare` tinyint(1) NOT NULL DEFAULT '0',
  `aspetto` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ammesso_per_anno` smallint unsigned DEFAULT NULL,
  `contattato_il` datetime DEFAULT NULL,
  `contattato_da` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `lingua` varchar(2) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `oidc_issuer` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `oidc_sub` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `oidc_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `soci_associazione_id_numero_socio_unique` (`associazione_id`,`numero_socio`),
  UNIQUE KEY `soci_associazione_id_email_unique` (`associazione_id`,`email`),
  UNIQUE KEY `uniq_assoc_cf` (`associazione_id`,`codice_fiscale`),
  UNIQUE KEY `uq_soci_codice_referral` (`codice_referral`),
  UNIQUE KEY `uq_soci_oidc` (`associazione_id`,`oidc_issuer`,`oidc_sub`),
  KEY `soci_cognome_nome_index` (`cognome`,`nome`),
  KEY `soci_sede_id_index` (`sede_id`),
  KEY `soci_tipo_socio_id_index` (`tipo_socio_id`),
  KEY `soci_categoria_socio_id_index` (`categoria_socio_id`),
  KEY `soci_rinnovo_token_index` (`rinnovo_token`),
  KEY `soci_nucleo_id_index` (`nucleo_id`),
  KEY `soci_associazione_id_telefono_normalizzato_index` (`associazione_id`,`telefono_normalizzato`),
  KEY `idx_soci_oidc` (`oidc_issuer`,`oidc_sub`),
  CONSTRAINT `soci_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `soci_categoria_socio_id_foreign` FOREIGN KEY (`categoria_socio_id`) REFERENCES `categorie_socio` (`id`) ON DELETE SET NULL,
  CONSTRAINT `soci_nucleo_id_foreign` FOREIGN KEY (`nucleo_id`) REFERENCES `nuclei` (`id`) ON DELETE SET NULL,
  CONSTRAINT `soci_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `soci_tipo_socio_id_foreign` FOREIGN KEY (`tipo_socio_id`) REFERENCES `tipi_socio` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `socio_mansioni`;
CREATE TABLE `socio_mansioni` (
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mansione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`socio_id`,`mansione_id`),
  KEY `socio_mansioni_mansione_id_index` (`mansione_id`),
  CONSTRAINT `socio_mansioni_mansione_id_foreign` FOREIGN KEY (`mansione_id`) REFERENCES `mansioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `socio_mansioni_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `socio_tags`;
CREATE TABLE `socio_tags` (
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tag_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`socio_id`,`tag_id`),
  KEY `socio_tags_tag_id_index` (`tag_id`),
  CONSTRAINT `socio_tags_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `socio_tags_tag_id_foreign` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `sondaggi`;
CREATE TABLE `sondaggi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `domanda` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `opzioni` json NOT NULL,
  `aperto_dal` datetime DEFAULT NULL,
  `aperto_al` datetime DEFAULT NULL,
  `solo_soci` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sondaggi_apertura` (`associazione_id`,`aperto_dal`,`aperto_al`),
  KEY `sondaggi_associazione_id_index` (`associazione_id`),
  CONSTRAINT `sondaggi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `spazi`;
CREATE TABLE `spazi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `capienza` int unsigned DEFAULT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `prenotabile_soci` tinyint(1) NOT NULL DEFAULT '0',
  `soci_approvazione` tinyint(1) NOT NULL DEFAULT '0',
  `soci_dalle` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `soci_alle` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `soci_giorni` json DEFAULT NULL,
  `soci_durata` smallint unsigned NOT NULL DEFAULT '60',
  `soci_anticipo_giorni` smallint unsigned NOT NULL DEFAULT '30',
  `soci_max_settimana` tinyint unsigned DEFAULT NULL,
  `soci_tariffa` decimal(8,2) NOT NULL DEFAULT '0.00',
  `soci_ore_annullo` smallint unsigned NOT NULL DEFAULT '24',
  `soci_ore_pagamento` smallint unsigned DEFAULT NULL,
  `soci_natura` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `spazi_sede_id_foreign` (`sede_id`),
  KEY `spazi_associazione_id_index` (`associazione_id`),
  CONSTRAINT `spazi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `spazi_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `spazi_backup`;
CREATE TABLE `spazi_backup` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(5) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dati` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `chiave_host` text COLLATE utf8mb4_unicode_ci,
  `copie` smallint unsigned NOT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `spese_bando`;
CREATE TABLE `spese_bando` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `bando_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `movimento_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `voce` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(12,2) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `spese_bando_associazione_id_foreign` (`associazione_id`),
  KEY `spese_bando_movimento_id_foreign` (`movimento_id`),
  KEY `spese_bando_bando_id_voce_index` (`bando_id`,`voce`),
  CONSTRAINT `spese_bando_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `spese_bando_bando_id_foreign` FOREIGN KEY (`bando_id`) REFERENCES `bandi` (`id`) ON DELETE CASCADE,
  CONSTRAINT `spese_bando_movimento_id_foreign` FOREIGN KEY (`movimento_id`) REFERENCES `movimenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `spese_cinque_per_mille`;
CREATE TABLE `spese_cinque_per_mille` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contributo_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `movimento_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `macrovoce` varchar(3) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(12,2) NOT NULL,
  `descrizione` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `da_accantonamento` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `spese_cinque_per_mille_associazione_id_foreign` (`associazione_id`),
  KEY `spese_cinque_per_mille_contributo_id_foreign` (`contributo_id`),
  KEY `spese_cinque_per_mille_movimento_id_foreign` (`movimento_id`),
  CONSTRAINT `spese_cinque_per_mille_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `spese_cinque_per_mille_contributo_id_foreign` FOREIGN KEY (`contributo_id`) REFERENCES `contributi_cinque_per_mille` (`id`) ON DELETE CASCADE,
  CONSTRAINT `spese_cinque_per_mille_movimento_id_foreign` FOREIGN KEY (`movimento_id`) REFERENCES `movimenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `spese_evento`;
CREATE TABLE `spese_evento` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(10,2) NOT NULL,
  `data` date NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_spese_evento_data` (`evento_id`,`data`),
  KEY `spese_evento_associazione_id_index` (`associazione_id`),
  CONSTRAINT `spese_evento_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `spese_evento_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `sponsor`;
CREATE TABLE `sponsor` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contatto_esterno_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `logo_url` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `livello` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'partner',
  `dal` date DEFAULT NULL,
  `al` date DEFAULT NULL,
  `visibile_sul_sito` tinyint(1) NOT NULL DEFAULT '0',
  `sito_url` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sponsor_assoc_visibile` (`associazione_id`,`visibile_sul_sito`),
  KEY `sponsor_contatto_esterno_id_foreign` (`contatto_esterno_id`),
  KEY `sponsor_associazione_id_index` (`associazione_id`),
  CONSTRAINT `sponsor_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `sponsor_contatto_esterno_id_foreign` FOREIGN KEY (`contatto_esterno_id`) REFERENCES `contatti_esterni` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `squadra_membri`;
CREATE TABLE `squadra_membri` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `squadra_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ruolo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `maglia` smallint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `squadra_membri_squadra_id_socio_id_unique` (`squadra_id`,`socio_id`),
  KEY `squadra_membri_associazione_id_foreign` (`associazione_id`),
  KEY `squadra_membri_socio_id_foreign` (`socio_id`),
  CONSTRAINT `squadra_membri_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `squadra_membri_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `squadra_membri_squadra_id_foreign` FOREIGN KEY (`squadra_id`) REFERENCES `squadre` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `squadre`;
CREATE TABLE `squadre` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `disciplina` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `categoria` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attiva` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `squadre_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `squadre_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `storico_attivita_socio`;
CREATE TABLE `storico_attivita_socio` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo_attivita` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `dettagli_json` json DEFAULT NULL,
  `data_attivita` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `storico_attivita_socio_socio_id_index` (`socio_id`),
  KEY `storico_attivita_socio_associazione_id_index` (`associazione_id`),
  KEY `storico_attivita_socio_utente_id_index` (`utente_id`),
  CONSTRAINT `storico_attivita_socio_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `storico_attivita_socio_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `storico_attivita_socio_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tag_associazioni`;
CREATE TABLE `tag_associazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tag_associazioni_nome_unique` (`nome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tags`;
CREATE TABLE `tags` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome_tag` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `colore` varchar(7) COLLATE utf8mb4_unicode_ci DEFAULT '#888888',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tags_associazione_id_nome_tag_unique` (`associazione_id`,`nome_tag`),
  CONSTRAINT `tags_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tariffe_evento`;
CREATE TABLE `tariffe_evento` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prezzo` decimal(10,2) NOT NULL,
  `extra` tinyint(1) NOT NULL DEFAULT '0',
  `riservata_soci` tinyint(1) NOT NULL DEFAULT '0',
  `quantita_massima` int unsigned DEFAULT NULL,
  `attiva` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `tariffe_evento_associazione_id_foreign` (`associazione_id`),
  KEY `tariffe_evento_evento_id_foreign` (`evento_id`),
  CONSTRAINT `tariffe_evento_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `tariffe_evento_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tessera_counters`;
CREATE TABLE `tessera_counters` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno` int NOT NULL,
  `ultimo_numero` int unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tessera_counters_associazione_id_anno_unique` (`associazione_id`,`anno`),
  CONSTRAINT `tessera_counters_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tessera_templates`;
CREATE TABLE `tessera_templates` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `titolo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT 'Template Tessera',
  `contenuto` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `disegno` json DEFAULT NULL,
  `disegno_bozza` json DEFAULT NULL,
  `disegno_versione` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `tessera_templates_associazione_id_tipo_socio_id_unique` (`associazione_id`,`tipo_socio_id`),
  KEY `tessera_templates_tipo_socio_id_index` (`tipo_socio_id`),
  CONSTRAINT `tessera_templates_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `tessera_templates_tipo_socio_id_foreign` FOREIGN KEY (`tipo_socio_id`) REFERENCES `tipi_socio` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tesseramenti_sportivi`;
CREATE TABLE `tesseramenti_sportivi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `affiliazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ente_nome` varchar(180) COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero_tessera` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `disciplina` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `qualifica_sportiva` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `agonista` tinyint(1) NOT NULL DEFAULT '0',
  `stagione` int NOT NULL,
  `data_inizio` date DEFAULT NULL,
  `data_scadenza` date DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `tesseramenti_sportivi_associazione_id_stagione_index` (`associazione_id`,`stagione`),
  KEY `tesseramenti_sportivi_socio_id_stagione_index` (`socio_id`,`stagione`),
  KEY `tesseramenti_sportivi_affiliazione_id_index` (`affiliazione_id`),
  CONSTRAINT `tesseramenti_sportivi_affiliazione_id_foreign` FOREIGN KEY (`affiliazione_id`) REFERENCES `affiliazioni_sportive` (`id`) ON DELETE SET NULL,
  CONSTRAINT `tesseramenti_sportivi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `tesseramenti_sportivi_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tessere`;
CREATE TABLE `tessere` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero_tessera` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno_validita` int NOT NULL,
  `anno_non_annullata` int DEFAULT NULL,
  `data_emissione` date NOT NULL,
  `data_scadenza` date NOT NULL,
  `tipo_scadenza` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Attiva',
  `qr_code_url` text COLLATE utf8mb4_unicode_ci,
  `template_tessera` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `evento_creazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `inviata_il` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tessere_associazione_id_numero_tessera_unique` (`associazione_id`,`numero_tessera`),
  UNIQUE KEY `uq_tessere_socio_anno` (`socio_id`,`anno_non_annullata`),
  KEY `tessere_associazione_id_anno_validita_index` (`associazione_id`,`anno_validita`),
  KEY `tessere_socio_id_associazione_id_data_emissione_index` (`socio_id`,`associazione_id`,`data_emissione`),
  KEY `tessere_socio_id_index` (`socio_id`),
  KEY `tessere_data_scadenza_index` (`data_scadenza`),
  KEY `tessere_template_tessera_index` (`template_tessera`),
  KEY `tessere_evento_creazione_id_index` (`evento_creazione_id`),
  CONSTRAINT `tessere_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `tessere_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tipi_abilitazione`;
CREATE TABLE `tipi_abilitazione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `durata_mesi` smallint unsigned DEFAULT NULL,
  `riservata` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tipi_abilitazione_associazione_id_nome_unique` (`associazione_id`,`nome`),
  CONSTRAINT `tipi_abilitazione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tipi_servizio`;
CREATE TABLE `tipi_servizio` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `unita` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_tipi_servizio_nome` (`associazione_id`,`nome`),
  CONSTRAINT `tipi_servizio_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tipi_socio`;
CREATE TABLE `tipi_socio` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci,
  `costo_tessera` decimal(10,2) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tipi_socio_associazione_id_nome_unique` (`associazione_id`,`nome`),
  CONSTRAINT `tipi_socio_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `trattamenti_dati`;
CREATE TABLE `trattamenti_dati` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `finalita` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `base_giuridica` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `interessati` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dati` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `destinatari` text COLLATE utf8mb4_unicode_ci,
  `trasferimenti` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `conservazione` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `misure` text COLLATE utf8mb4_unicode_ci,
  `rivisto_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trattamenti_dati_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `trattamenti_dati_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `turni`;
CREATE TABLE `turni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` date NOT NULL,
  `ora_inizio` time NOT NULL,
  `ora_fine` time NOT NULL,
  `posti` smallint unsigned NOT NULL DEFAULT '1',
  `mansione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `spazio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `progetto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'aperto',
  `auto_conferma` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `richiede_registro_volontari` tinyint(1) NOT NULL DEFAULT '0',
  `luogo` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `latitudine` decimal(9,6) DEFAULT NULL,
  `longitudine` decimal(9,6) DEFAULT NULL,
  `revisione` int unsigned NOT NULL DEFAULT '0',
  `esito_sopralluogo` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`),
  KEY `idx_turni_assoc_data` (`associazione_id`,`data`),
  KEY `idx_turni_assoc_stato_data` (`associazione_id`,`stato`,`data`),
  KEY `turni_mansione_id_foreign` (`mansione_id`),
  KEY `turni_evento_id_foreign` (`evento_id`),
  KEY `turni_spazio_id_foreign` (`spazio_id`),
  KEY `turni_progetto_id_foreign` (`progetto_id`),
  KEY `turni_associazione_id_index` (`associazione_id`),
  CONSTRAINT `turni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `turni_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `turni_mansione_id_foreign` FOREIGN KEY (`mansione_id`) REFERENCES `mansioni` (`id`) ON DELETE SET NULL,
  CONSTRAINT `turni_progetto_id_foreign` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `turni_spazio_id_foreign` FOREIGN KEY (`spazio_id`) REFERENCES `spazi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `turni_assegnazioni`;
CREATE TABLE `turni_assegnazioni` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `turno_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'proposto',
  `ore_effettive` decimal(5,2) DEFAULT NULL,
  `motivo_rinuncia` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `valore_orario` decimal(6,2) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_turni_assegnazioni_turno_socio` (`turno_id`,`socio_id`),
  KEY `idx_turni_assegnazioni_socio_stato` (`socio_id`,`stato`),
  KEY `turni_assegnazioni_associazione_id_index` (`associazione_id`),
  CONSTRAINT `turni_assegnazioni_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `turni_assegnazioni_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `turni_assegnazioni_turno_id_foreign` FOREIGN KEY (`turno_id`) REFERENCES `turni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `turni_contributi`;
CREATE TABLE `turni_contributi` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `turno_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `testo` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `turni_contributi_associazione_id_foreign` (`associazione_id`),
  KEY `turni_contributi_turno_id_foreign` (`turno_id`),
  KEY `turni_contributi_socio_id_foreign` (`socio_id`),
  CONSTRAINT `turni_contributi_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `turni_contributi_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL,
  CONSTRAINT `turni_contributi_turno_id_foreign` FOREIGN KEY (`turno_id`) REFERENCES `turni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tutele`;
CREATE TABLE `tutele` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `valida_dal` date NOT NULL,
  `valida_al` date DEFAULT NULL,
  `verificata_at` timestamp NOT NULL,
  `revocata_at` timestamp NULL DEFAULT NULL,
  `creata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `revocata_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `tutele_account_id_foreign` (`account_id`),
  KEY `tutele_socio_id_foreign` (`socio_id`),
  KEY `tutele_creata_da_foreign` (`creata_da`),
  KEY `tutele_revocata_da_foreign` (`revocata_da`),
  KEY `tutele_associazione_id_account_id_socio_id_index` (`associazione_id`,`account_id`,`socio_id`),
  CONSTRAINT `tutele_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `tutele_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `tutele_creata_da_foreign` FOREIGN KEY (`creata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `tutele_revocata_da_foreign` FOREIGN KEY (`revocata_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `tutele_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `update_logs`;
CREATE TABLE `update_logs` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `from_version` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `to_version` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'avviato',
  `backup_path` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `messaggio_errore` text COLLATE utf8mb4_unicode_ci,
  `eseguito_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `avviato_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `completato_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `update_logs_stato_avviato_at_index` (`stato`,`avviato_at`),
  KEY `update_logs_eseguito_da_foreign` (`eseguito_da`),
  CONSTRAINT `update_logs_eseguito_da_foreign` FOREIGN KEY (`eseguito_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `utente_sedi`;
CREATE TABLE `utente_sedi` (
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`utente_id`,`sede_id`),
  KEY `utente_sedi_sede_id_index` (`sede_id`),
  CONSTRAINT `utente_sedi_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE CASCADE,
  CONSTRAINT `utente_sedi_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `utenti`;
CREATE TABLE `utenti` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cognome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ruolo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `limitato_sedi` tinyint(1) NOT NULL DEFAULT '0',
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `invito_token` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `invito_scade_at` timestamp NULL DEFAULT NULL,
  `last_login` datetime DEFAULT NULL,
  `remember_token` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `two_factor_secret` text COLLATE utf8mb4_unicode_ci,
  `two_factor_recovery_codes` text COLLATE utf8mb4_unicode_ci,
  `two_factor_confirmed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `accesso_fino_al` date DEFAULT NULL,
  `accesso_avvisato_per` date DEFAULT NULL,
  `aspetto` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `obbligo_2fa_dal` datetime DEFAULT NULL,
  `google_sub` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `google_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `oidc_issuer` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `oidc_sub` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `oidc_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `senza_password` tinyint(1) NOT NULL DEFAULT '0',
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `socio_impronta` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `utenti_email_unique` (`email`),
  UNIQUE KEY `utenti_google_sub_unique` (`google_sub`),
  UNIQUE KEY `utenti_oidc_issuer_oidc_sub_unique` (`oidc_issuer`,`oidc_sub`),
  UNIQUE KEY `utenti_socio_id_unique` (`socio_id`),
  KEY `utenti_associazione_id_index` (`associazione_id`),
  CONSTRAINT `utenti_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `utenti_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `valori_campi_personalizzati`;
CREATE TABLE `valori_campi_personalizzati` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `campo_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `valore` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `valori_campi_personalizzati_socio_id_campo_id_unique` (`socio_id`,`campo_id`),
  KEY `valori_campi_personalizzati_socio_id_index` (`socio_id`),
  KEY `valori_campi_personalizzati_campo_id_index` (`campo_id`),
  CONSTRAINT `valori_campi_personalizzati_campo_id_foreign` FOREIGN KEY (`campo_id`) REFERENCES `campi_personalizzati` (`id`) ON DELETE CASCADE,
  CONSTRAINT `valori_campi_personalizzati_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `verbale_firmatari`;
CREATE TABLE `verbale_firmatari` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `verbale_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `utente_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nome` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ruolo` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `firmato_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `metodo` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `impronta` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `invitato_il` timestamp NULL DEFAULT NULL,
  `codice` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `codice_scade_il` timestamp NULL DEFAULT NULL,
  `tentativi` smallint unsigned NOT NULL DEFAULT '0',
  `codici_oggi` smallint unsigned NOT NULL DEFAULT '0',
  `codici_il` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `verbale_firmatari_verbale_id_index` (`verbale_id`),
  KEY `verbale_firmatari_associazione_id_index` (`associazione_id`),
  KEY `verbale_firmatari_socio_id_index` (`socio_id`),
  KEY `verbale_firmatari_utente_id_index` (`utente_id`),
  CONSTRAINT `verbale_firmatari_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `verbale_firmatari_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL,
  CONSTRAINT `verbale_firmatari_utente_id_foreign` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `verbale_firmatari_verbale_id_foreign` FOREIGN KEY (`verbale_id`) REFERENCES `verbali` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `verbali`;
CREATE TABLE `verbali` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titolo` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero` int DEFAULT NULL,
  `anno` int DEFAULT NULL,
  `data_riunione` date NOT NULL,
  `tipo_riunione` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `presenti` text COLLATE utf8mb4_unicode_ci,
  `ordine_del_giorno` text COLLATE utf8mb4_unicode_ci,
  `deliberazioni` text COLLATE utf8mb4_unicode_ci,
  `allegati` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `approvato` tinyint(1) NOT NULL DEFAULT '0',
  `approvato_da` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_approvazione` date DEFAULT NULL,
  `evento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `visibile_ai_soci` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_verbali_assoc_anno_numero` (`associazione_id`,`anno`,`numero`),
  KEY `verbali_associazione_id_index` (`associazione_id`),
  KEY `verbali_approvato_da_index` (`approvato_da`),
  KEY `idx_verbali_assoc_data` (`associazione_id`,`data_riunione`),
  KEY `verbali_evento_id_index` (`evento_id`),
  CONSTRAINT `verbali_approvato_da_foreign` FOREIGN KEY (`approvato_da`) REFERENCES `utenti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `verbali_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `verbali_evento_id_foreign` FOREIGN KEY (`evento_id`) REFERENCES `eventi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `versioni_testo`;
CREATE TABLE `versioni_testo` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero` int unsigned DEFAULT NULL,
  `titolo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `testo` mediumtext COLLATE utf8mb4_unicode_ci,
  `novita` text COLLATE utf8mb4_unicode_ci,
  `valida_dal` date DEFAULT NULL,
  `chiedi_presa_visione` tinyint(1) NOT NULL DEFAULT '0',
  `pubblicata_at` datetime DEFAULT NULL,
  `avviso_inviato_at` datetime DEFAULT NULL,
  `promemoria` tinyint(1) NOT NULL DEFAULT '0',
  `promemoria_inviato_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `versioni_testo_associazione_id_tipo_numero_unique` (`associazione_id`,`tipo`,`numero`),
  CONSTRAINT `versioni_testo_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `viaggi_mezzo`;
CREATE TABLE `viaggi_mezzo` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attrezzatura_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `autista` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `progetto_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `motivo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `partito_il` datetime NOT NULL,
  `km_prima` int unsigned DEFAULT NULL,
  `km_partenza` int unsigned NOT NULL,
  `rientrato_il` datetime DEFAULT NULL,
  `km_rientro` int unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `viaggi_mezzo_associazione_id_foreign` (`associazione_id`),
  KEY `viaggi_mezzo_socio_id_foreign` (`socio_id`),
  KEY `viaggi_mezzo_progetto_id_foreign` (`progetto_id`),
  KEY `viaggi_mezzo_attrezzatura_id_partito_il_index` (`attrezzatura_id`,`partito_il`),
  CONSTRAINT `viaggi_mezzo_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `viaggi_mezzo_attrezzatura_id_foreign` FOREIGN KEY (`attrezzatura_id`) REFERENCES `attrezzature` (`id`) ON DELETE CASCADE,
  CONSTRAINT `viaggi_mezzo_progetto_id_foreign` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE SET NULL,
  CONSTRAINT `viaggi_mezzo_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `violazioni_dati`;
CREATE TABLE `violazioni_dati` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scoperta_il` datetime NOT NULL,
  `descrizione` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `interessati_numero` int unsigned DEFAULT NULL,
  `dati_coinvolti` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `conseguenze` text COLLATE utf8mb4_unicode_ci,
  `misure` text COLLATE utf8mb4_unicode_ci,
  `rischio` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `motivazione_rischio` text COLLATE utf8mb4_unicode_ci,
  `notificata_il` timestamp NULL DEFAULT NULL,
  `interessati_avvisati_il` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `violazioni_dati_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `violazioni_dati_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `voci_preventivo`;
CREATE TABLE `voci_preventivo` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `anno` smallint unsigned NOT NULL,
  `categoria_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `importo` decimal(12,2) NOT NULL,
  `nota` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `voci_preventivo_associazione_id_anno_categoria_id_unique` (`associazione_id`,`anno`,`categoria_id`),
  KEY `voci_preventivo_categoria_id_foreign` (`categoria_id`),
  CONSTRAINT `voci_preventivo_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `voci_preventivo_categoria_id_foreign` FOREIGN KEY (`categoria_id`) REFERENCES `categorie_movimento` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `voci_trasparenza`;
CREATE TABLE `voci_trasparenza` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `elenco_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `soggetto` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `codice_fiscale` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `importo` decimal(12,2) NOT NULL,
  `incassato_il` date DEFAULT NULL,
  `causale` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `movimento_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `da_prima_nota` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `voci_trasparenza_elenco_id_movimento_id_unique` (`elenco_id`,`movimento_id`),
  KEY `voci_trasparenza_associazione_id_foreign` (`associazione_id`),
  KEY `voci_trasparenza_movimento_id_foreign` (`movimento_id`),
  CONSTRAINT `voci_trasparenza_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `voci_trasparenza_elenco_id_foreign` FOREIGN KEY (`elenco_id`) REFERENCES `elenchi_trasparenza` (`id`) ON DELETE CASCADE,
  CONSTRAINT `voci_trasparenza_movimento_id_foreign` FOREIGN KEY (`movimento_id`) REFERENCES `movimenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `votanti_elezione`;
CREATE TABLE `votanti_elezione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `elezione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `turno` tinyint unsigned NOT NULL DEFAULT '1',
  `votante_socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `rappresentato_socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_votanti_elezione_turno_rappresentato` (`elezione_id`,`turno`,`rappresentato_socio_id`),
  KEY `votanti_elezione_votante_socio_id_foreign` (`votante_socio_id`),
  KEY `votanti_elezione_rappresentato_socio_id_foreign` (`rappresentato_socio_id`),
  KEY `votanti_elezione_associazione_id_index` (`associazione_id`),
  CONSTRAINT `votanti_elezione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `votanti_elezione_elezione_id_foreign` FOREIGN KEY (`elezione_id`) REFERENCES `elezioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `votanti_elezione_rappresentato_socio_id_foreign` FOREIGN KEY (`rappresentato_socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `votanti_elezione_votante_socio_id_foreign` FOREIGN KEY (`votante_socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `votanti_riunione`;
CREATE TABLE `votanti_riunione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `votazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `votante_socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `rappresentato_socio_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_votanti_riunione_rappresentato` (`votazione_id`,`rappresentato_socio_id`),
  KEY `votanti_riunione_votante_socio_id_foreign` (`votante_socio_id`),
  KEY `votanti_riunione_rappresentato_socio_id_foreign` (`rappresentato_socio_id`),
  KEY `votanti_riunione_associazione_id_index` (`associazione_id`),
  CONSTRAINT `votanti_riunione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `votanti_riunione_rappresentato_socio_id_foreign` FOREIGN KEY (`rappresentato_socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `votanti_riunione_votante_socio_id_foreign` FOREIGN KEY (`votante_socio_id`) REFERENCES `soci` (`id`) ON DELETE CASCADE,
  CONSTRAINT `votanti_riunione_votazione_id_foreign` FOREIGN KEY (`votazione_id`) REFERENCES `votazioni_riunione` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `votazioni_riunione`;
CREATE TABLE `votazioni_riunione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `riunione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `punto_indice` smallint unsigned NOT NULL,
  `esito` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `favorevoli` smallint unsigned NOT NULL DEFAULT '0',
  `contrari` smallint unsigned NOT NULL DEFAULT '0',
  `astenuti` smallint unsigned NOT NULL DEFAULT '0',
  `segreta` tinyint(1) NOT NULL DEFAULT '0',
  `aperta_at` datetime DEFAULT NULL,
  `chiusa_at` datetime DEFAULT NULL,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_votazioni_riunione_punto` (`riunione_id`,`punto_indice`),
  KEY `votazioni_riunione_associazione_id_index` (`associazione_id`),
  CONSTRAINT `votazioni_riunione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `votazioni_riunione_riunione_id_foreign` FOREIGN KEY (`riunione_id`) REFERENCES `riunioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `voti_riunione`;
CREATE TABLE `voti_riunione` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `votazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `opzione` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `socio_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_voti_riunione_opzione` (`votazione_id`,`opzione`),
  KEY `voti_riunione_socio_id_foreign` (`socio_id`),
  KEY `voti_riunione_associazione_id_index` (`associazione_id`),
  CONSTRAINT `voti_riunione_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `voti_riunione_socio_id_foreign` FOREIGN KEY (`socio_id`) REFERENCES `soci` (`id`) ON DELETE SET NULL,
  CONSTRAINT `voti_riunione_votazione_id_foreign` FOREIGN KEY (`votazione_id`) REFERENCES `votazioni_riunione` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `webhook_consegne`;
CREATE TABLE `webhook_consegne` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `webhook_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `evento` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contenuto` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `stato` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_attesa',
  `tentativi` smallint unsigned NOT NULL DEFAULT '0',
  `codice_http` smallint unsigned DEFAULT NULL,
  `errore` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `webhook_consegne_associazione_id_foreign` (`associazione_id`),
  KEY `webhook_consegne_webhook_id_created_at_index` (`webhook_id`,`created_at`),
  CONSTRAINT `webhook_consegne_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE,
  CONSTRAINT `webhook_consegne_webhook_id_foreign` FOREIGN KEY (`webhook_id`) REFERENCES `webhook_uscita` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `webhook_uscita`;
CREATE TABLE `webhook_uscita` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `associazione_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nome` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `segreto` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `eventi` json NOT NULL,
  `attivo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `webhook_uscita_associazione_id_foreign` (`associazione_id`),
  CONSTRAINT `webhook_uscita_associazione_id_foreign` FOREIGN KEY (`associazione_id`) REFERENCES `associazioni` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration già applicate dallo schema: `php artisan migrate` eseguirà solo quelle nuove.
INSERT INTO `migrations` (`migration`, `batch`) VALUES
('0001_01_01_000000_create_users_table', 1),
('0001_01_01_000001_create_cache_table', 1),
('0001_01_01_000002_create_jobs_table', 1),
('2022_12_14_083707_create_settings_table', 1),
('2026_06_11_095830_create_activity_log_table', 1),
('2026_06_11_095830_create_media_table', 1),
('2026_06_11_095830_create_permission_tables', 1),
('2026_06_11_095831_create_health_tables', 1),
('2026_06_11_095831_create_schedule_monitor_tables', 1),
('2026_06_11_095844_create_personal_access_tokens_table', 1),
('2026_06_11_100001_create_associazioni_table', 1),
('2026_06_11_100002_create_utenti_table', 1),
('2026_06_11_100003_create_sedi_table', 1),
('2026_06_11_100004_create_tipi_socio_table', 1),
('2026_06_11_100005_create_categorie_socio_table', 1),
('2026_06_11_100006_create_soci_table', 1),
('2026_06_11_100007_create_tessere_table', 1),
('2026_06_11_100008_create_tessera_templates_table', 1),
('2026_06_11_100009_create_saved_filters_table', 1),
('2026_06_11_100010_create_quote_table', 1),
('2026_06_11_100011_create_eventi_table', 1),
('2026_06_11_100012_create_eventi_partecipanti_table', 1),
('2026_06_11_100013_create_documenti_table', 1),
('2026_06_11_100014_create_documenti_socio_table', 1),
('2026_06_11_100015_create_campi_personalizzati_table', 1),
('2026_06_11_100016_create_valori_campi_personalizzati_table', 1),
('2026_06_11_100017_create_tags_table', 1),
('2026_06_11_100018_create_socio_tags_table', 1),
('2026_06_11_100019_create_storico_attivita_socio_table', 1),
('2026_06_11_100020_create_gruppi_dinamici_table', 1),
('2026_06_11_100021_create_verbali_table', 1),
('2026_06_11_100022_create_scadenze_table', 1),
('2026_06_11_100023_create_smtp_settings_table', 1),
('2026_06_11_100024_create_payment_gateway_settings_table', 1),
('2026_06_11_100025_create_email_templates_table', 1),
('2026_06_11_100026_create_email_queue_table', 1),
('2026_06_11_100027_create_email_log_table', 1),
('2026_06_11_100028_create_api_keys_table', 1),
('2026_06_11_110000_add_email_module_improvements', 1),
('2026_06_11_110000_extend_documenti_verbali_scadenze_module', 1),
('2026_06_11_120000_create_notifications_table', 1),
('2026_06_11_120000_create_tessera_counters_table', 1),
('2026_06_11_130000_add_frontend_pubblico_to_associazioni_table', 1),
('2026_06_11_130001_add_campi_prenotazioni_to_eventi_table', 1),
('2026_06_11_130002_create_accounts_table', 1),
('2026_06_11_130003_create_prenotazioni_table', 1),
('2026_06_11_140000_add_iscrizioni_config_to_associazioni_table', 1),
('2026_06_11_140001_add_approvazione_iscrizioni_to_eventi_table', 1),
('2026_06_11_140002_add_approvazione_to_prenotazioni_table', 1),
('2026_06_11_140003_create_richieste_iscrizione_table', 1),
('2026_06_12_090000_make_account_id_nullable_on_richieste_iscrizione', 1),
('2026_06_12_100000_add_vita_sociale_foundation', 1),
('2026_06_12_110000_add_gestione_foundation', 1),
('2026_06_12_150000_add_convocazioni_e_trasparenza', 1),
('2026_06_13_100000_add_organizzazione_foundation', 1),
('2026_06_13_110000_backfill_codice_referral_soci', 1),
('2026_06_13_120000_extend_promemoria_inviati_per_riferimento', 1),
('2026_06_13_160000_create_update_logs_table', 1),
('2026_10_22_100000_add_associazione_id_to_settings_table', 1),
('2026_10_22_120000_add_google_event_id_to_eventi_table', 1),
('2026_10_23_100000_add_sedi_perimetro', 1),
('2026_10_23_110000_create_consensi_table', 1),
('2026_10_23_120000_add_limitato_sedi_to_utenti_table', 1),
('2026_10_24_100000_create_richieste_registrazione_table', 1),
('2026_10_24_110000_add_email_verificata_to_richieste_registrazione', 1),
('2026_10_25_100000_create_crm_opportunita_table', 1),
('2026_10_27_100000_add_assemblea_soci_to_riunioni', 1),
('2026_10_27_110000_create_deleghe_riunione_table', 1),
('2026_10_27_120000_add_voto_online_assemblea', 1),
('2026_10_27_130000_create_elezioni_tables', 1),
('2026_10_27_140000_create_proposte_tables', 1),
('2026_10_27_150000_create_conflitti_interesse_tables', 1),
('2026_10_27_160000_create_manuale_operativo_tables', 1),
('2026_10_27_170000_create_discussioni_tables', 1),
('2026_10_27_180000_create_rubrica_soci_tables', 1),
('2026_10_27_190000_create_bilanci_sociali_table', 1),
('2026_11_05_100100_add_checkin_posti_origine_to_prenotazioni', 1),
('2026_11_05_120000_add_snapshot_intestatario_to_ricevute_table', 1),
('2026_11_05_120100_add_unique_socio_anno_to_tessere_table', 1),
('2026_11_13_100000_add_invito_to_utenti_table', 1),
('2026_11_13_110000_hash_api_keys_table', 1),
('2026_11_13_120000_backfill_expires_at_personal_access_tokens', 1),
('2026_11_13_130000_add_cariche_confermate_at_to_elezioni_table', 1),
('2026_11_13_140500_add_globale_to_api_keys_table', 1),
('2026_11_13_150000_create_iscrizioni_da_confermare_table', 1),
('2026_11_16_100000_sospendi_chiavi_api_globali_preesistenti', 1),
('2026_12_01_100000_add_gruppo_e_allegati_to_discussioni', 1),
('2026_12_01_100000_create_calendario_feed_tokens_table', 1),
('2026_12_01_110000_add_immagini_to_bilanci_sociali_table', 1),
('2026_12_02_100000_add_ballottaggio_liste_avvisi_to_elezioni', 1),
('2026_12_02_100000_add_codice_categoria_to_attrezzature', 1),
('2026_12_02_100000_add_dati_nascita_to_soci_table', 1),
('2026_12_02_100000_add_default_hash_to_email_templates_table', 1),
('2026_12_02_100000_add_telefono_normalizzato_to_soci_table', 1),
('2026_12_02_100000_create_chiusure_table', 1),
('2026_12_02_100000_create_documenti_verificabili_table', 1),
('2026_12_02_100000_create_email_log_conteggi_table', 1),
('2026_12_02_100000_create_importazioni_table', 1),
('2026_12_02_100000_create_presenze_sede_table', 1),
('2026_12_02_100100_create_revisioni_inventario_tables', 1),
('2026_12_02_110000_add_anonimizzata_at_to_presenze_sede_table', 1),
('2026_12_02_110000_add_avanzamento_to_importazioni_table', 1),
('2026_12_02_110000_create_estratto_conto_righe_table', 1),
('2026_12_02_120000_create_pagamenti_da_verificare_table', 1),
('2026_12_02_130000_add_prenotazioni_to_estratto_conto_e_ricevute', 1),
('2026_12_02_140000_add_manuale_to_estratto_conto_righe', 1),
('2026_12_02_150000_add_socio_id_to_ricevute_table', 1),
('2026_12_03_120000_create_ricevuta_counters_table', 1),
('2026_12_09_100000_add_certificato_to_documenti_socio', 1),
('2026_12_10_100000_add_qualifica_to_soci', 1),
('2026_12_10_100100_create_affiliazioni_sportive_table', 1),
('2026_12_10_100200_create_tesseramenti_sportivi_table', 1),
('2026_12_11_100000_add_categoria_to_quote', 1),
('2026_12_11_100100_create_corsi_table', 1),
('2026_12_11_100200_add_corso_id_to_eventi', 1),
('2026_12_11_100300_create_piani_abbonamento_table', 1),
('2026_12_11_100400_create_iscrizioni_corso_table', 1),
('2026_12_11_100500_create_carnet_table', 1),
('2026_12_11_100600_create_carnet_movimenti_table', 1),
('2026_12_12_100000_create_istruttori_table', 1),
('2026_12_12_100100_create_corso_istruttore_table', 1),
('2026_12_12_100200_add_istruttore_id_to_eventi', 1),
('2026_12_12_100300_create_compensi_istruttori_table', 1),
('2026_12_12_100400_create_ore_istruttori_table', 1),
('2026_12_13_100000_add_verifica_to_documenti_socio', 1),
('2026_12_13_100100_create_firme_modulo_table', 1),
('2026_12_13_100200_add_allegati_to_iscrizioni_da_confermare', 1),
('2026_12_14_100000_add_natura_fiscale', 1),
('2026_12_14_100100_add_dati_fiscali_to_ricevute', 1),
('2026_12_14_100200_add_tutore_codice_fiscale_to_soci', 1),
('2026_12_15_100000_add_rate_e_servizi_corsi', 1),
('2026_12_15_100100_add_modalita_to_firme_modulo', 1),
('2026_12_15_100200_add_anno_riferimento_to_ricevute', 1),
('2026_12_20_100000_soglie_compensi_predefinite_asd', 1),
('2026_12_20_100200_add_detrazione_in_attesa_to_ricevute', 1),
('2026_12_20_100300_add_iva_to_categorie_movimento_e_movimenti', 1),
('2026_12_20_100400_add_fatturazione_to_piani_abbonamento', 1),
('2026_12_20_100500_add_chiave_scalo_to_carnet_movimenti', 1),
('2026_12_20_100600_create_periodi_corso_tables', 1),
('2026_12_20_100700_add_quote_tolte_al_ritiro_to_iscrizioni_corso', 1),
('2026_12_21_160000_create_tutele_table', 1),
('2026_12_21_160100_add_socio_tutelato_to_prenotazioni', 1),
('2026_12_22_100000_add_pagata_da_account_to_quote_e_prenotazioni', 1),
('2026_12_22_120000_add_rendiconto_per_cassa', 1),
('2026_12_22_140000_create_cinque_per_mille_tables', 1),
('2026_12_22_160000_create_fatture_tables', 1),
('2026_12_22_170000_create_banca_sepa_e_satispay', 1),
('2026_12_22_170100_create_donazioni_ricorrenti_e_raccolte', 1),
('2026_12_22_170200_create_rimborsi_spese_e_preventivo', 1),
('2026_12_22_180000_create_registri_e_protocollo', 1),
('2026_12_22_180100_create_safeguarding', 1),
('2026_12_22_180200_create_registro_trattamenti_e_violazioni', 1),
('2026_12_22_180300_create_bandi', 1),
('2026_12_22_190000_create_convenzioni_materiale_e_push', 1),
('2026_12_22_190100_create_richieste_firma', 1),
('2026_12_22_200000_create_webhook_uscita', 1),
('2026_12_24_100000_add_ricorso_to_richieste_iscrizione', 1),
('2026_12_24_110000_create_link_accesso_table', 1),
('2026_12_24_120000_create_esercizi_table', 1),
('2026_12_24_125000_make_email_nullable_on_soci', 1),
('2026_12_24_130000_create_lettere_tables', 1),
('2026_12_24_140000_add_dimensioni_to_rendiconti_cassa', 1),
('2026_12_24_150000_create_trasparenza_tables', 1),
('2026_12_24_160000_create_conti_tables', 1),
('2026_12_24_170000_add_codice_pagamento_to_quote', 1),
('2026_12_24_170000_add_indirizzo_esterno_to_elenchi_trasparenza', 1),
('2026_12_24_180000_add_forfettari_to_rimborsi_spese', 1),
('2026_12_24_190000_create_riduzioni_quota_table', 1),
('2026_12_24_200000_add_preavviso_decadenza_to_quote', 1),
('2026_12_24_210000_create_incassi_online_table', 1),
('2026_12_24_220000_create_tariffe_evento_tables', 1),
('2026_12_24_230000_create_pagamenti_prenotazione_table', 1),
('2026_12_24_235000_add_quota_to_lettera_destinatari_table', 1),
('2026_12_25_100000_create_proposte_ore_table', 1),
('2026_12_25_110000_add_iscrizioni_online_to_corsi', 1),
('2026_12_25_120000_add_prenotazioni_soci_to_spazi', 1),
('2026_12_25_130000_create_schede_minore_tables', 1),
('2026_12_25_140000_create_squadre_tables', 1),
('2026_12_26_010001_add_invio_email_to_tessere', 1),
('2026_12_26_020001_create_sedute_ammissione_tables', 1),
('2026_12_26_030000_add_natura_scelta_to_categorie_movimento', 1),
('2026_12_26_040000_add_valore_orario_volontari', 1),
('2026_12_26_050001_create_comunicazioni_programmate_table', 1),
('2026_12_26_060000_create_preferenze_riepilogo', 1),
('2026_12_26_070001_add_controllo_dominio_to_smtp_settings', 1),
('2026_12_26_080001_create_movimenti_ricorrenti_tables', 1),
('2026_12_26_100000_create_modelli_delibera_table', 1),
('2026_12_26_100001_create_pagamenti_cumulativi_tables', 1),
('2026_12_26_110000_create_abilitazioni_tables', 1),
('2026_12_26_110001_add_annullo_e_rinvio_to_eventi', 1),
('2026_12_26_110002_create_rimborsi_prenotazioni_table', 1),
('2026_12_26_110003_add_rimborsi_online', 1),
('2026_12_26_120000_create_sinistri_table', 1),
('2026_12_26_120001_add_accesso_fino_al_to_utenti_table', 1),
('2026_12_26_130000_create_manifestazioni_sorte_table', 1),
('2026_12_26_130001_create_modelli_esportazione_table', 1),
('2026_12_26_140000_add_email_errori_to_soci_table', 1),
('2026_12_26_140001_add_documenti_per_i_soci', 1),
('2026_12_26_150000_create_moduli_tables', 1),
('2026_12_26_150001_add_firma_con_codice_ai_verbali', 1),
('2026_12_26_160000_create_conservazione_tables', 1),
('2026_12_26_160001_create_richieste_recesso_table', 1),
('2026_12_26_170000_create_esportazioni_table', 1),
('2026_12_26_170001_create_versioni_testo_tables', 1),
('2026_12_26_170012_add_tipo_to_esportazioni_table', 1),
('2026_12_26_180000_create_beneficiari_tables', 1),
('2026_12_26_180001_create_attestati_partecipazione_table', 1),
('2026_12_26_190001_create_candidature_volontari_table', 1),
('2026_12_26_200001_create_scambi_turno_table', 1),
('2026_12_26_210001_create_controlli_attrezzatura_tables', 1),
('2026_12_26_211001_create_viaggi_mezzo_table', 1),
('2026_12_26_220001_add_aspetto_to_utenti_soci_accounts', 1),
('2026_12_26_230001_create_sessioni_staff_table', 1),
('2026_12_26_240001_create_esecuzioni_backup_table', 1),
('2026_12_26_240002_create_spazi_backup_table', 1),
('2026_12_26_250001_create_azioni_esterne_tables', 1),
('2026_12_26_260000_add_disegno_to_tessera_templates', 1),
('2026_12_26_290001_add_documento_to_consensi', 1),
('2026_12_26_300001_add_google_to_utenti_table', 1),
('2026_12_27_010001_add_domande_cartacee', 1),
('2026_12_27_120000_add_associazione_id_to_activity_log_table', 1),
('2026_12_27_130000_add_anno_to_sedute_ammissione_table', 1),
('2026_12_28_010001_create_tag_associazioni_tables', 1),
('2026_12_28_020001_create_ambiti_plugin_table', 1),
('2026_12_28_030001_add_ammesso_per_anno_to_soci_table', 1),
('2026_12_29_010001_add_rate_scelte_to_piani_abbonamento_table', 1),
('2026_12_29_020001_add_su_carta_to_rimborsi_spese_table', 1),
('2026_12_29_030001_add_conto_id_to_righe_banca_table', 1),
('2026_12_29_040001_create_prenotazione_partecipanti_table', 1),
('2026_12_29_050001_add_telegram_inviato_at_to_annunci_and_eventi_tables', 1),
('2026_12_30_010001_add_oidc_to_utenti_table', 1),
('2026_12_30_020001_add_senza_password_to_utenti_table', 1),
('2026_12_31_010001_converti_permessi_api', 1),
('2026_12_31_020001_add_autore_etichetta_to_note_socio_table', 1),
('2026_12_31_030001_add_termini_e_collegamenti_to_protocollo_table', 1),
('2026_12_31_040001_add_url_remoto_to_riunioni_table', 1),
('2026_12_31_050001_add_coordinate_to_eventi_table', 1),
('2026_12_31_060001_add_oidc_to_sessioni_staff_table', 1),
('2026_12_31_070001_create_richieste_segreteria_tables', 1),
('2026_12_31_080001_create_passaggi_consegne_tables', 1),
('2026_12_31_090001_add_contattato_to_soci_table', 1),
('2026_12_31_100001_add_pagina_to_raccolte_fondi_table', 1),
('2026_12_31_110001_create_richieste_prestito_table', 1),
('2026_12_31_120001_create_appuntamenti_tables', 1),
('2026_12_31_130001_create_passaggi_auto_tables', 1),
('2026_12_31_140001_add_lingua_to_soci_and_email_templates', 1),
('2026_12_31_150001_add_promemoria_to_protocollo_table', 1),
('2026_12_31_150002_add_donazione_to_ricevute_table', 1),
('2026_12_31_160001_create_registri_archiviati_table', 1),
('2026_12_31_160002_add_telegram_inviato_at_to_raccolte_and_mansioni_tables', 1),
('2026_12_31_170001_add_scheda_uscita_to_eventi_table', 1),
('2026_12_31_170002_add_emergenza_to_prenotazione_partecipanti_table', 1),
('2026_12_31_170003_add_richiede_registro_volontari_to_turni_table', 1),
('2026_12_31_170004_add_ritrovo_e_relazione_to_turni_table', 1),
('2026_12_31_170005_create_turni_contributi_table', 1),
('2026_12_31_170006_add_istruttoria_to_moduli', 1),
('2026_12_31_170007_create_progetti_indicatori_tables', 1),
('2026_12_31_170008_add_webhook_inviato_at_to_annunci', 1),
('2026_12_31_180001_add_socio_to_utenti_table', 1),
('2026_12_31_180002_create_passkey_soci_table', 1),
('2026_12_31_190001_add_iban_to_rimborsi_e_fatture', 1),
('2026_12_31_190002_create_bonifici_tables', 1),
('2027_01_02_090001_add_annullata_to_quote', 1),
('2027_01_02_100001_make_account_id_nullable_on_prenotazioni', 1),
('2027_01_02_120001_add_oidc_to_soci_table', 1);

SET FOREIGN_KEY_CHECKS = 1;
