import json
import random
import sys
from decimal import Decimal as D, ROUND_HALF_UP, getcontext

getcontext().prec = 80

SEED = 20261218
GROSS_MAX = 10**14 - 1
LINE_MAX = 999_999_999
DOC_MAX = 9_999_999_999
KINDS = ["vat", "withholding", "agricultural_compensation", "other"]
EFFECTS = ["add", "subtract"]
CODES = [None, None, "E1", "S2", "RE"]
DISCOUNTS = [0, 0, 0, 500, 1250, 333, 3333, 1, 9999, 10000, 50, 2500]
RATES = [0, 400, 1000, 2100, 1900, 200, 750, 1, 1525, 1500, 50, 100]


def fmt(value, scale):
    sign = "-" if value < 0 else ""
    digits = str(abs(value)).rjust(scale + 1, "0")
    return sign + digits[:-scale] + "." + digits[-scale:]


def half_up(value):
    sign = 1 if value >= 0 else -1
    return sign * int(abs(value).quantize(D(1), rounding=ROUND_HALF_UP))


def calculate_line(q, p, d, concepts):
    if abs(q * p) > GROSS_MAX:
        return "GROSS_OVERFLOW"
    subtotal = half_up(D(q) * D(p) / D(1000) / D(10000) * D(100))
    discount = half_up(D(subtotal) * D(d) / D(10000))
    base = subtotal - discount
    amounts = [half_up(D(base) * D(rate) / D(10000)) for (_, _, rate, _) in concepts]
    added = sum(a for a, c in zip(amounts, concepts) if c[3] == "add")
    subtracted = sum(a for a, c in zip(amounts, concepts) if c[3] == "subtract")
    total = base + added - subtracted
    values = [subtotal, discount, base, added, subtracted, total] + amounts
    if any(abs(v) > LINE_MAX for v in values):
        return "LINE_LIMIT_EXCEEDED"
    return [subtotal, discount, base, amounts, added, subtracted, total]


def concept_sort_key(kind, code, rate, effect):
    return (KINDS.index(kind), code is not None, code or "", rate, EFFECTS.index(effect))


def calculate_document(lines):
    sums = [0] * 6
    rows = {}
    for q, p, d, concepts in lines:
        result = calculate_line(q, p, d, concepts)
        for i, v in enumerate([result[0], result[1], result[2], result[4], result[5], result[6]]):
            sums[i] += v
        for concept, amount in zip(concepts, result[3]):
            key = concept_sort_key(*concept)
            base_sum, amount_sum = rows.get(key, (0, 0))
            rows[key] = (base_sum + result[2], amount_sum + amount)
    breakdown = [[KINDS[k[0]], k[2] if k[1] else None, k[3], EFFECTS[k[4]], b, a] for k, (b, a) in sorted(rows.items())]
    values = sums + [a for (_, _, _, _, _, a) in breakdown]
    if any(abs(v) > DOC_MAX for v in values):
        return "DOCUMENT_LIMIT_EXCEEDED"
    return [sums, breakdown]


def has_tie(q, p, d, concepts):
    gross = abs(q * p)
    if gross % 100000 == 50000:
        return True
    subtotal = half_up(D(q) * D(p) / D(1000) / D(10000) * D(100))
    if abs(subtotal * d) % 10000 == 5000:
        return True
    base = subtotal - half_up(D(subtotal) * D(d) / D(10000))
    return any(abs(base * rate) % 10000 == 5000 for (_, _, rate, _) in concepts)


def random_concepts(rng, max_count):
    count = rng.choice([0, 1, 1, 1, 2, 3][: max_count + 3])
    return [
        (rng.choice(KINDS), rng.choice(CODES), rng.choice(RATES + [rng.randint(0, 10000)]), rng.choice(EFFECTS))
        for _ in range(count)
    ]


def ordinary(rng):
    q = rng.randint(1, 5_000_000)
    p = rng.randint(0, 5_000_000)
    d = rng.choice(DISCOUNTS + [rng.randint(0, 10000)])
    return q, p, d, random_concepts(rng, 3)


def tie(rng):
    for _ in range(100000):
        q = rng.choice([500 * rng.randrange(1, 40, 2), rng.randint(1, 20000)])
        p = rng.choice([100 * rng.randrange(1, 400, 2), rng.randint(0, 50000)])
        d = rng.choice(DISCOUNTS)
        concepts = random_concepts(rng, 3)
        if has_tie(q, p, d, concepts):
            return q, p, d, concepts
    raise RuntimeError("no tie found")


def negative(rng):
    q, p, d, concepts = ordinary(rng)
    flip = rng.choice([(-1, 1), (1, -1), (-1, -1)])
    return q * flip[0], p * flip[1], d, concepts


def near_limit(rng):
    q = rng.randint(3_000_000_000, 9_999_999_999)
    mode = rng.choice(["gross", "line", "line"])
    target = GROSS_MAX if mode == "gross" else LINE_MAX * 100000
    p = max(0, min(9_999_999_999, target // q + rng.randint(-3, 3)))
    sign = rng.choice([1, 1, -1])
    return q * sign, p, rng.choice([0, 0, 500]), random_concepts(rng, 1)


def huge(rng):
    return rng.randint(1, 9_999_999_999), rng.randint(0, 9_999_999_999), rng.choice(DISCOUNTS), random_concepts(rng, 1)


STRATEGIES = [(ordinary, 40), (tie, 25), (negative, 10), (near_limit, 15), (huge, 10)]


def draw(rng):
    pick = rng.randint(1, 100)
    for strategy, weight in STRATEGIES:
        if pick <= weight:
            return strategy(rng)
        pick -= weight


def encode(q, p, d, concepts):
    return {
        "q": fmt(q, 3),
        "p": fmt(p, 4),
        "d": fmt(d, 2),
        "c": [[k, c, fmt(r, 2), e] for (k, c, r, e) in concepts],
    }


def main(case_count, document_count, directory):
    rng = random.Random(SEED)
    with open(directory + "/oracle_lines.jsonl", "w", newline="\n") as handle:
        for _ in range(case_count):
            line = draw(rng)
            record = encode(*line)
            record["r"] = calculate_line(*line)
            handle.write(json.dumps(record, separators=(",", ":")) + "\n")
    with open(directory + "/oracle_documents.jsonl", "w", newline="\n") as handle:
        for _ in range(document_count):
            big = rng.random() < 0.2
            lines = []
            for _ in range(rng.randint(9, 14) if big else rng.randint(1, 8)):
                line = ordinary(rng)
                if big:
                    line = (rng.randint(2_000_000_000, 3_300_000_000), 30000, 0, line[3][:1])
                if isinstance(calculate_line(*line), list):
                    lines.append(line)
            if not lines:
                continue
            record = {"l": [encode(*line) for line in lines], "r": calculate_document(lines)}
            handle.write(json.dumps(record, separators=(",", ":")) + "\n")


if __name__ == "__main__":
    main(int(sys.argv[1]), int(sys.argv[2]), sys.argv[3])
