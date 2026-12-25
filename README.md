# OBRAA for Omeka S

[![DOI](https://zenodo.org/badge/DOI/10.5281/zenodo.25638349.svg)](https://doi.org/10.5281/zenodo.25638349)

[![License: GPL v3](https://img.shields.io/badge/License-GPLv3-blue.svg)](LICENSE)
[![Omeka S](https://img.shields.io/badge/Omeka%20S-%5E4.0.0-1f6feb.svg)](https://omeka.org/s/)
[![OBRAA](https://img.shields.io/badge/OBRAA-obraa.org-1f6feb.svg)](https://obraa.org)

Back up your Omeka S collection links to the Internet Archive, opt out of AI scraping, and keep verifiable proof of where your files came from, without moving your files off your server.

## Why Museums, Archives, and Digital Collections Use This Module

Running an open Omeka S collection comes with four common headaches:

- **Save your exhibition pages to the Internet Archive:** When a grant ends or a website moves, collection links break. Every public item page synced through this module is automatically queued for backup in the Internet Archive.
- **Tell AI scrapers not to train on your collection:** Keep your items open for students, researchers, and human visitors while adding standard AI opt-out signals directly to your public Omeka S item pages and your public OBRAA record.
- **Keep proof of origin even when files are downloaded and reshared:** Social media and downloads strip credits and embedded metadata. This module reads the file checksum Omeka S already stores on your uploaded media and ties it to a permanent record, so anyone can verify an original file later without you ever uploading your master scans, audio, or video.
- **Works with your existing IDs, or creates free permanent links for you:** Already have DOIs, ARKs, or ISBNs on your items (including from Omeka S's official `PersistentIdentifiers` module)? They are synced automatically. Have items without any permanent ID yet? Turn on the optional free link setting and OBRAA will assign a permanent link (`ark:...`) and append it to `dcterms:identifier` without touching your local accession numbers.

Your images, audio, videos, and private drafts never leave your Omeka S server.

## How It Works

```mermaid
flowchart LR
    O["Your Omeka S Site<br/>(Public Items + Built-in File Checksum)"] --> M["OBRAA Module<br/>(Skips Private Items & Local URLs)"]
    M -->|"Item Metadata Only<br/>(No File Uploads)"| D["OBRAA (dx.obraa.org)"]
    D --> IA["Internet Archive<br/>(Automatic Page Backup)"]
    D --> AI["AI Opt-Out Signals<br/>(Your Site + Public Record)"]
    D --> P["obraa.org Public Catalog<br/>(Global Discovery)"]
```

## What Leaves Your Server vs. What Stays Private

| Sent to OBRAA (`dx.obraa.org`) | Never Sent (Stays on Your Server) |
| :--- | :--- |
| Public item link, title, description, creator names, date, publisher, license | Uploaded images, scans, audio, videos, or PDFs |
| Existing permanent ID (DOI, ARK, Handle, ISBN, ISSN, ISAN, etc.) | Private or draft items (`is_public = false`) |
| Built-in Omeka S file checksum (only when a media file is attached) | Localhost, staging, or internal intranet links |
| AI opt-out choice and optional AI disclosure tag | User accounts, passwords, emails, or private curatorial notes |

## Installation

### 1. Get an OBRAA Partner API Token

Sign in at [obraa.org/organization](https://obraa.org/organization) and generate an API token (`ob_partner_...`).

### 2. Install the Module in Omeka S

**Option A: Upload ZIP (No Command Line)**
1. Download the repository ZIP from GitHub and unzip it.
2. Rename the unzipped folder from `omeka-s-obraa-main` to **`Obraa`** (Omeka S requires the folder name to match the module name).
3. Upload the `Obraa` folder into your Omeka S `/modules/` directory.
4. Go to **Admin -> Modules** and click **Install** next to **OBRAA**.

**Option B: Git Clone**
```bash
cd /path/to/omeka-s/modules
git clone https://github.com/pinoyseoul/omeka-s-obraa.git Obraa
```

### 3. Configure & Sync Existing Items

1. Click **Configure** next to **OBRAA** in **Admin -> Modules**.
2. Paste your **OBRAA API Token** and verify your **Public Omeka S Site URL** (auto-detected).
3. Click **Submit**. Omeka S will immediately test the connection and display your organization name.
4. To back up items you already published before installing this module, check **Sync all existing public items now (background job)** and click **Submit**.

## Settings Overview

| Setting | Default | What It Does |
| :--- | :--- | :--- |
| **OBRAA API Token** | *(required)* | Connects your Omeka S site to your organization account on `obraa.org`. |
| **Public Omeka S Site URL** | *(auto-detected)* | Your public website URL (e.g. `https://collection.mymuseum.org`), used by background sync jobs. |
| **Preferred Omeka S Site Slug** | *(blank)* | Optional site slug; leave blank to use the first public site assigned to each item. |
| **Automatically sync public items when saved** | On | Keeps OBRAA and Internet Archive backups updated whenever public items are added or edited. |
| **Create free permanent links (ARKs) for items without an ID** | Off | Optional. Assigns a free OBRAA ARK to public items that have an uploaded media file and appends it safely to `dcterms:identifier`. |
| **Opt out of AI training and scraping by default** | On | Marks your synced records as opted out of commercial AI training. |
| **Add AI opt-out headers directly to public Omeka S item pages** | On | Sends AI opt-out HTTP headers on your own Omeka S public item pages. |
| **Default AI Disclosure Tag** | Human-created | Lets you declare whether collection items are human-created, assisted, or synthetic. |
| **Mark deleted items as withdrawn in OBRAA** | On | Leaves a clean withdrawal notice in OBRAA if a synced item is deleted from Omeka S. |

## Technical Details

- **HTTP AI Opt-Out Headers:** Emits `TDM-Reservation: 1`, `Content-Usage: ai=n`, and `X-Robots-Tag: noai, noimageai` on public Omeka S item responses before output flush.
- **Native Checksum & No Fabrication:** Reads Omeka S's built-in `MediaRepresentation::sha256()` value (strict 64-hex); omits `sha256` whenever an item has no file hash.
- **Self-Healing Safeguards:** Skips private items and localhost/private IP URLs cleanly; automatically retries `409 IMMUTABLE_INITIAL_FINGERPRINT` updates without `sha256`; reuses `existingSlug` on `409 DUPLICATE_FINGERPRINT`; retries `429`/`5xx` responses honoring `Retry-After`; masks tokens (`ob_partner_***xxxx`) in all messages; and wraps all Omeka S hooks in `try/catch (\Throwable)` so a network outage never blocks saving an item.
- **Running Unit Tests (PHP 8.1+):**
  ```bash
  php tests/ObraaClientTest.php
  ```

## Companion Module

Looking for a neutral, OBRAA-free module that resolves 50+ European persistent identifier systems in Omeka S? See [`omeka-s-pidmr`](https://github.com/pinoyseoul/omeka-s-pidmr).

## License

GNU General Public License v3.0 or later (`GPL-3.0-or-later`), matching Omeka S core and official modules. See [LICENSE](LICENSE). Software metadata is in [codemeta.json](codemeta.json).
