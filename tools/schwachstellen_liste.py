#!/usr/bin/env python3
"""Baut sicherheit/schwachstellen.json aus den CVE-Meldungen des Joomla-Projekts.

Aufruf: python3 tools/schwachstellen_liste.py <Ordner mit cvelistV5> [Ausgabedatei]

Quelle ist https://github.com/CVEProject/cvelistV5 (nur Einträge, die das Joomla-Projekt als
Meldestelle veröffentlicht hat). Läuft täglich als GitHub Action, braucht nur Python 3.
"""
import datetime
import glob
import json
import os
import re
import subprocess
import sys

HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CORE = "joomla"
MINIMUM = 500  # Weniger Einträge bedeuten, dass beim Einlesen etwas schiefging.


def key(text):
    """Name nur aus Kleinbuchstaben und Ziffern ("SP Page Builder" -> "sppagebuilder")."""
    return re.sub(r"[^a-z0-9]", "", text.lower().replace("+", "plus"))


def product_name(text):
    """Entfernt Zusätze wie "extension for Joomla" oder "(Free, Pro)"."""
    text = re.sub(r"^[\w.-]+\.(?:com|cz|fr|net|org|de)\s*(?:-\s*)?", "", text.strip())
    text = re.sub(r"\((?:[^)]*\b(?:free|pro)\b[^)]*)\)", " ", text, flags=re.I)
    text = re.sub(r"\s+(?:extension|component|plugin|module|template)?\s*(?:pro\s+)?for joomla!?(?: and wordpress)?(?: \d)?$", "", text.strip(), flags=re.I)
    return re.sub(r"\s+", " ", text).strip()


def keys_for(product):
    """Alle Schreibweisen, unter denen das Produkt installiert sein kann."""
    name = product_name(product)
    found = [key(re.sub(r"\([^)]*\)", " ", name))]
    # "Joomla Content Editor (JCE)" -> jce, "… (plg_system_nrframework)" -> nrframework
    for inner in re.findall(r"\(([^)]*)\)", name):
        found.append(key(re.sub(r"^(?:com|pkg|mod|lib|plg_[a-z0-9-]+)_", "", inner.strip())))
    # "JEM - Joomla Event Manager"
    if " - " in name:
        found.append(key(name.split(" - ")[0]))
    # Die Pro-Ausgabe heißt in Joomla meist genauso wie die freie.
    found += [k[:-3] for k in found if k.endswith("pro") and len(k) > 6]
    return [k for k in dict.fromkeys(found) if k]


def ranges(versions):
    result = []
    for v in versions:
        if v.get("status") != "affected":
            continue
        text = str(v.get("version", "")).strip()
        upto = v.get("lessThanOrEqual")
        below = v.get("lessThan")
        if upto or below:
            result.append([text, str(upto or below), 0 if upto else 1])
            continue
        m = re.fullmatch(r"v?(\d[\w.]*)\s*[-–]\s*v?(\d[\w.]*)", text)
        if m:
            result.append([m.group(1), m.group(2), 0])
        elif re.fullmatch(r"v?\d[\w.]*", text):
            result.append([text.lstrip("v"), text.lstrip("v"), 0])
        else:
            print("Version nicht lesbar:", text, file=sys.stderr)
    return result


def score(record):
    best = 0.0
    boxes = [record["containers"].get("cna", {})] + record["containers"].get("adp", [])
    # Die Bewertung der Meldestelle gilt; andere nur, wenn sie fehlt.
    for box in boxes:
        for metric in box.get("metrics", []):
            for name, data in metric.items():
                if name.startswith("cvss") and isinstance(data, dict):
                    best = max(best, float(data.get("baseScore") or 0))
        if best:
            break
    return best


def exploited(record):
    return any(
        metric.get("other", {}).get("type") == "kev"
        for box in record["containers"].get("adp", [])
        for metric in box.get("metrics", [])
    )


def clean_title(title):
    title = re.sub(r"^\s*(?:Joomla ?!?(?: / WordPress)? )?Extension - [^ ]+(?: / [^-]+)? - ", "", title)
    title = re.sub(r"^\s*(?:Joomla!? Core - )?\[(\d+)\] - (?:Core - )?", "", title)
    return re.sub(r"\s+", " ", title).strip()[:220]


def main():
    source = sys.argv[1]
    target = sys.argv[2] if len(sys.argv) > 2 else os.path.join(HERE, "sicherheit", "schwachstellen.json")
    with open(os.path.join(HERE, "sicherheit", "zuordnung.json"), encoding="utf-8") as f:
        aliases = json.load(f)["zuordnung"]

    entries = []
    for path in glob.glob(os.path.join(source, "cves", "*", "*", "CVE-*.json")):
        with open(path, encoding="utf-8") as f:
            raw = f.read()
        if "oomla" not in raw:
            continue
        record = json.loads(raw)
        meta = record["cveMetadata"]
        if meta.get("assignerShortName") != "Joomla" or meta.get("state") != "PUBLISHED":
            continue
        cna = record["containers"]["cna"]
        for affected in cna.get("affected", []):
            product = str(affected.get("product", ""))
            span = ranges(affected.get("versions", []))
            if not span:
                continue
            if product == "Joomla! CMS":
                names, elements = [CORE], []
            elif product.startswith("Joomla! Framework"):
                continue  # steckt im Joomla-Kern und wird dort gemeldet
            else:
                names = keys_for(product)
                elements = list(dict.fromkeys(e for n in names for e in aliases.get(n, [])))
            entry = {
                "id": meta["cveId"],
                "datum": meta.get("datePublished", "")[:10],
                "titel": clean_title(cna.get("title", "")),
                "hersteller": str(affected.get("vendor", "")),
                "produkt": "Joomla" if names == [CORE] else product_name(product),
                "namen": names,
                "versionen": span,
                "wert": score(record),
            }
            if elements:
                entry["elemente"] = elements
            if exploited(record):
                entry["ausgenutzt"] = 1
            entries.append(entry)

    if len(entries) < MINIMUM:
        sys.exit("Nur %d Einträge gefunden, die Liste bleibt unverändert." % len(entries))

    entries.sort(key=lambda e: (e["datum"], e["id"], e["produkt"]), reverse=True)
    stand = subprocess.run(
        ["git", "-C", source, "log", "-1", "--format=%ct"], capture_output=True, text=True, check=True
    ).stdout.strip()
    stand = datetime.datetime.fromtimestamp(int(stand), datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")

    lines = ",\n".join(json.dumps(e, ensure_ascii=False, separators=(",", ":")) for e in entries)
    head = json.dumps(
        {"format": 1, "stand": stand, "quelle": "CVE-Programm, Meldestelle Joomla! Project", "anzahl": len(entries)},
        ensure_ascii=False,
    )
    with open(target, "w", encoding="utf-8") as f:
        f.write(head[:-1] + ', "eintraege": [\n' + lines + "\n]}\n")
    print(len(entries), "Einträge, Stand", stand)


if __name__ == "__main__":
    main()
