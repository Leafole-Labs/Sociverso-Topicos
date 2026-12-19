"""Minimal RFC 8785 (JCS) canonicalization for Sociverso test vectors.

Scope: supports the JSON value types used by Sociverso payloads (objects,
arrays, strings, booleans, null, integers). Floating-point numbers are not
used in signed Sociverso payloads; if encountered, this implementation uses
Python's repr-like formatting that matches ES6 for common cases and raises
for NaN/Infinity.

This module exists to generate/verify conformance vectors. The PHP runtime
ships its own equivalent implementation (Sociverso/Core/Crypto/Jcs.php).
"""

from __future__ import annotations

import math
import json
from typing import Any


def canonicalize(value: Any) -> str:
    return _serialize(value)


def _serialize(value: Any) -> str:
    if value is None:
        return "null"
    if value is True:
        return "true"
    if value is False:
        return "false"
    if isinstance(value, int) and not isinstance(value, bool):
        return str(value)
    if isinstance(value, float):
        if math.isnan(value) or math.isinf(value):
            raise ValueError("NaN/Infinity not allowed in JCS")
        # RFC 8785 / ES6 number serialization
        return _number_to_string(value)
    if isinstance(value, str):
        return json.dumps(value, ensure_ascii=False, separators=(",", ":"))
    if isinstance(value, list):
        return "[" + ",".join(_serialize(v) for v in value) + "]"
    if isinstance(value, dict):
        # RFC 8785: sort keys by UTF-16 code units
        keys = sorted(value.keys(), key=_utf16_key)
        return "{" + ",".join(_serialize(k) + ":" + _serialize(value[k]) for k in keys) + "}"
    raise TypeError(f"Unsupported type for JCS: {type(value)!r}")


def _utf16_key(s: str) -> list[int]:
    # Sort by UTF-16 code unit sequence as per RFC 8785
    units: list[int] = []
    for ch in s:
        cp = ord(ch)
        if cp <= 0xFFFF:
            units.append(cp)
        else:
            cp -= 0x10000
            units.append(0xD800 + (cp >> 10))
            units.append(0xDC00 + (cp & 0x3FF))
    return units


def _number_to_string(n: float) -> str:
    # Handle -0.0
    if n == 0.0:
        return "0"
    sign = "-" if n < 0 else ""
    n = abs(n)
    # Use Python's formatting then normalize to ES6-like form
    # For integers represented as float
    if n.is_integer() and n < 1e21:
        return sign + str(int(n))
    # Scientific notation thresholds per ES6: |n| >= 1e21 or |n| < 1e-6 and !=0
    # Use repr gives shortest round-trip; normalize exponent
    from decimal import Decimal, Context, InvalidOperation
    # Try to represent precisely enough
    s = repr(n)
    if 'e' in s or 'E' in s:
        mant, exp = s.lower().split('e')
        exp_i = int(exp)
        # normalize mantissa
        if '.' in mant:
            left, right = mant.split('.')
            digits = left + right
            exp_i = exp_i - len(right)
        else:
            digits = mant
        digits = digits.lstrip('0') or '0'
        # remove trailing zeros in mantissa
        # ES6: keep as needed
        return sign + _format_es6_decimal(digits, exp_i)
    # plain decimal
    if '.' in s:
        left, right = s.split('.')
        digits = (left + right).lstrip('0') or '0'
        exp_i = -len(right) + (len(left.lstrip('0') or '0') - len((left.lstrip('0') or '0')))
        # easier: compute from value
        pass
    # Fallback: use Decimal string
    d = Decimal(s)
    # convert to ES6
    tup = d.as_tuple()
    digits = ''.join(str(x) for x in tup.digits) or '0'
    exp_i = tup.exponent + len(tup.digits) - 1
    # adjust
    k = len(tup.digits)
    n_exp = k + tup.exponent - 1
    return sign + _format_es6_decimal(digits, n_exp)


def _format_es6_decimal(digits: str, n_exp: int) -> str:
    # digits: significant digits string, n_exp: scientific exponent (n = d.ddd * 10^n_exp)
    # trim trailing zeros
    digits = digits.rstrip('0') or '0'
    k = len(digits)
    if k <= n_exp + 1 <= 21:
        # integer-like
        return digits + ('0' * (n_exp + 1 - k))
    if 0 <= n_exp <= 21:
        # decimal point inside
        return digits[:n_exp + 1] + '.' + digits[n_exp + 1:]
    if -6 <= n_exp < 0:
        return '0.' + ('0' * (-n_exp - 1)) + digits
    # scientific notation
    if k == 1:
        mant = digits
    else:
        mant = digits[0] + '.' + digits[1:]
    exp_sign = '+' if n_exp >= 0 else '-'
    return mant + 'e' + exp_sign + str(abs(n_exp))
