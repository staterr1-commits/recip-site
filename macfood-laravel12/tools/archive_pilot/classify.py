#!/usr/bin/env python3
"""Classify the open-recipe-archive pilot records (read-only).

Reads open-recipe-archive.zip without modifying it and writes a decisions
JSON: which records are imported, which are skipped (non-food, duplicate),
and review flags (similar pairs, incomplete, depends on another recipe,
suspected OCR). Nothing is merged or rewritten automatically and no title is
changed: titles stay exactly as in the archive until checked against the
original scan. For titles containing Greek/Cyrillic look-alike letters a
Latin spelling is only suggested (title_suggestion), never applied.

Usage: python3 -I tools/archive_pilot/classify.py <open-recipe-archive.zip> database/data/archive_pilot_decisions.json
"""
import argparse, collections, hashlib, json, re, sys, unicodedata, zipfile

ALLOWED = [
    "australian-table|The English and Australian Cookery Book", "australian-table|The Art of Living in Australia",
    "indian-kitchen|Culinary Jottings for Madras", "indian-kitchen|The Indian Cookery Book",
    "jewish-kitchen|An Easy and Economical Book of Jewish Cookery", "jewish-kitchen|The Jewish Manual",
    "louisiana-creole|La Cuisine Creole", "ottoman-turkish|A Turkish Cookery Book",
    "victorian-britain|The Book of Household Management", "ye-old-american|The Boston Cooking-School Cook Book",
    "ye-old-american|The Whitehouse Cookbook", "ye-old-american|Common Sense in the Household",
    "ye-old-american|Miss Leslie's Complete Cookery", "ye-old-american|The Virginia Housewife; Or, Methodical Cook",
    "ye-old-american|American Cookery",
]
EXCLUDED = ["hollandse-keuken|Kookboek van de Amsterdamse Huishoudschool"]

# Exact-duplicate groups: the record to keep (reviewed by hand, see audit report).
KEEP = {
    "ottoman-turkish/emrud-tatlusi", "ottoman-turkish/k-ymekli-kaddyif", "ottoman-turkish/nevi-uglier",
    "ottoman-turkish/nokhud-chorbassi", "ottoman-turkish/s-buniye-helwdssi", "ottoman-turkish/serdy-tel-kaddyifi",
    "ottoman-turkish/tarhhctna-chorbassi", "ottoman-turkish/tekir-betlighi-pulalcissi", "ottoman-turkish/yimurta-l-kmassi",
    "victorian-britain/scalloped-fish-2", "victorian-britain/hodge-podge-2", "victorian-britain/boot-polish",
}

NONFOOD = re.compile(r"\b(boots?|shoes?|blacking|soaps?|ink|cement|varnish|glue|whitewash|furniture|mildew|moths?|bugs|rats|candles?|pomades?|hair|teeth|tooth|lotions?|ointments?|plaster|liniment|salve|cosmetics?|cologne|corns|chilblains|freckles|cold cream|perfumes?|bandoline|dentifrice|washing|cleaning|to clean|to wash|scouring|bleaching|dyes?|dyeing|polish(ing)?)\b", re.I)
NONFOOD_EXTRA = re.compile(r"\b(remedy for scurf|freckle remedy)\b", re.I)
# Reviewed false positives of the title rule (food recipes).
NONFOOD_FALSE = {"australian-table/maleskikes-polish-pancakes", "jewish-kitchen/pike-polish-fashion", "victorian-britain/polish-tartlets-2", "ye-old-american/polish-tartlets",
                 "ye-old-american/cold-cream-sauce", "ye-old-american/directions-for-cleaning-calf-s-head-and-feet"}
DEPENDS = re.compile(r"\b(same (way )?as|as directed (for|in|on)|in the same (way|manner) as|see (page|recipe|under|above|below)|like the (preceding|last|above)|(preceding|above|previous|foregoing) (recipe|receipt)|page \d+|(recipe|receipt) no\.? ?\d+)\b", re.I)
HOMOGLYPH = {"а": "a", "е": "e", "о": "o", "р": "p", "с": "c", "у": "y", "х": "x", "і": "i", "ι": "i", "ο": "o", "α": "a", "ν": "v", "κ": "k"}
OCR_TR = re.compile(r"[bcdfghjklmnpqrstvwxz]{4,}|\b\w*(dt|bb|hh|kd|lk)\w*\b", re.I)


def norm(s):
    s = unicodedata.normalize("NFKD", s).encode("ascii", "ignore").decode().lower()
    return re.sub(r"[^a-z0-9]+", " ", s).strip()


def section(body, name):
    m = re.search(r"## " + name + r"\s*\n(.*?)(?=\n## |\Z)", body, re.S)
    return [x for x in (m.group(1).split("\n") if m else []) if x.strip()]


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("zip")
    ap.add_argument("out")
    a = ap.parse_args()

    sha = hashlib.sha256(open(a.zip, "rb").read()).hexdigest()
    R, counts = [], collections.Counter()
    with zipfile.ZipFile(a.zip) as z:
        names = sorted(n for n in z.namelist() if re.search(r"collections/[^/]+/recipes\.jsonl$", n))
        for n in names:
            col = n.split("/")[-2]
            for ln, raw in enumerate(z.read(n).decode("utf-8").split("\n"), 1):
                if not raw.strip():
                    continue
                r = json.loads(raw)
                key = col + "|" + r["source_title"]
                counts["total"] += 1
                if key in EXCLUDED:
                    counts["excluded_source"] += 1
                    continue
                if key not in ALLOWED:
                    counts["deferred_source"] += 1
                    continue
                R.append({"key": f"{col}/{r['slug']}", "collection": col, "slug": r["slug"], "line": ln,
                          "record_sha256": hashlib.sha256(raw.encode("utf-8")).hexdigest(),
                          "title": r["title"], "source_title": r["source_title"], "body": r["body"]})

    for r in R:
        ing, d = section(r["body"], "Ingredients"), section(r["body"], "Directions")
        r["_ing"], r["_dir"] = ing, d
        w = norm(" ".join(ing + d)).split()
        r["_nb"] = " ".join(w)
        r["_sh"] = set(zip(w, w[1:], w[2:])) or {tuple(w)}
        r["flags"], r["similar_to"] = [], []
        r["decision"], r["excluded_reason"], r["duplicate_of"], r["duplicate_group"] = "import", None, None, None
        r["title_original"], r["title_suggestion"] = r["title"], None

    # Non-food.
    for r in R:
        if r["key"] not in NONFOOD_FALSE and (NONFOOD.search(r["title"]) or NONFOOD_EXTRA.search(r["title"])):
            r["decision"], r["excluded_reason"] = "skip", "non_food"

    # Exact duplicates: keep one per group.
    groups = collections.defaultdict(list)
    for r in R:
        groups[hashlib.sha1(r["_nb"].encode()).hexdigest()].append(r)
    gi = 0
    for g in groups.values():
        if len(g) < 2:
            continue
        gi += 1
        keep = [r for r in g if r["key"] in KEEP]
        if len(keep) != 1:
            sys.exit(f"exact group without exactly one keeper: {[r['key'] for r in g]}")
        for r in g:
            r["duplicate_group"] = f"exact-{gi:02d}"
            if r is not keep[0]:
                r["duplicate_of"] = keep[0]["key"]
                if r["decision"] == "import":
                    r["decision"], r["excluded_reason"] = "skip", "exact_duplicate"
                r["flags"].append("exact_duplicate")
    unused_keep = KEEP - {r["key"] for g in groups.values() if len(g) > 1 for r in g}
    if unused_keep:
        sys.exit(f"keepers not in any exact group: {unused_keep}")

    # Near-identical pairs (>= 0.9): flag both for manual review, never merge.
    inv = collections.defaultdict(list)
    for i, r in enumerate(R):
        for s in r["_sh"]:
            inv[s].append(i)
    cand = collections.Counter()
    for ids in inv.values():
        if 1 < len(ids) <= 200:
            for x in range(len(ids)):
                for y in range(x + 1, len(ids)):
                    cand[(ids[x], ids[y])] += 1
    pairs = 0
    for (x, y), n in cand.items():
        if n < 3:
            continue
        A, B = R[x], R[y]
        if A["_nb"] == B["_nb"]:
            continue
        j = len(A["_sh"] & B["_sh"]) / len(A["_sh"] | B["_sh"])
        if j >= 0.9:
            pairs += 1
            A["similar_to"].append({"key": B["key"], "score": round(j, 3)})
            B["similar_to"].append({"key": A["key"], "score": round(j, 3)})
    for r in R:
        if r["similar_to"]:
            r["similar_to"].sort(key=lambda x: (-x["score"], x["key"]))
            r["flags"].append("similar_review")

    # Incomplete or dependent: flag only, never rewritten.
    for r in R:
        d, ing = r["_dir"], r["_ing"]
        dtext = " ".join(d)
        if DEPENDS.search(dtext):
            r["flags"].append("depends_on_other_recipe")
        first = re.sub(r"^\d+\.\s*", "", d[0]) if d else ""
        inc = []
        if len(r["body"]) < 150: inc.append("very_short")
        if len(d) == 1 and len(first) < 60: inc.append("single_short_step")
        if first and first[0].islower(): inc.append("fragment_start")
        if len(ing) >= 3 and len(dtext) < 40: inc.append("directions_too_short")
        if inc:
            r["flags"].append("incomplete")
            r["incomplete_reasons"] = inc

    # OCR: flag only. Look-alike letters get a suggested spelling, not applied.
    for r in R:
        t = r["title"]
        if any(c in HOMOGLYPH for c in t):
            r["title_suggestion"] = "".join(HOMOGLYPH.get(c, c) for c in t)
            r["flags"].append("ocr_homoglyph_suspected")
        if r["collection"] == "ottoman-turkish" and OCR_TR.search(t):
            r["flags"].append("ocr_title_suspected")

    out = []
    for r in R:
        out.append({k: r.get(k) for k in ("key", "collection", "slug", "line", "record_sha256", "title_original", "title_suggestion",
                                           "decision", "excluded_reason", "duplicate_of", "duplicate_group", "similar_to",
                                           "flags", "incomplete_reasons")})
    summary = collections.Counter(r["decision"] for r in R)
    reasons = collections.Counter(r["excluded_reason"] for r in R if r["excluded_reason"])
    flags = collections.Counter(f for r in R for f in r["flags"])
    imp = [r for r in R if r["decision"] == "import"]
    meta = {
        "generated_by": "tools/archive_pilot/classify.py",
        "archive_sha256": sha,
        "archive_counts": dict(counts),
        "selected": len(R),
        "decisions": dict(summary),
        "skip_reasons": dict(reasons),
        "flags_all_selected": dict(flags),
        "flags_among_imported": dict(collections.Counter(f for r in imp for f in r["flags"])),
        "imported_needing_review": sum(1 for r in imp if set(r["flags"]) & {"similar_review", "incomplete", "depends_on_other_recipe", "ocr_title_suspected", "ocr_homoglyph_suspected"}),
        "imported_clean": sum(1 for r in imp if not (set(r["flags"]) & {"similar_review", "incomplete", "depends_on_other_recipe", "ocr_title_suspected", "ocr_homoglyph_suspected"})),
        "similar_pairs_ge_0_9": pairs,
        "exact_groups": gi,
    }
    json.dump({"meta": meta, "records": out}, open(a.out, "w", encoding="utf-8"), ensure_ascii=False, indent=1)
    print(json.dumps(meta, ensure_ascii=False, indent=1))


if __name__ == "__main__":
    main()
