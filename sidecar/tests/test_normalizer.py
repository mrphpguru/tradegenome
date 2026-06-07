"""Field-mapping tests for neo_client's Kotak raw → stable-contract normalizers.

The fixtures below are taken verbatim from the official Kotak Neo API
Documentation (docs/Kotak_Neo_API_Documentation.pdf) sample responses, so these
tests pin our field names to the documented schema. The account used in dev is
empty, so this is how we verify mappings without live fills (Phase 2). When real
fills appear (Phase 4), diff /positions?raw=1 and /tradebook?raw=1 against these.
"""
from __future__ import annotations

import neo_client


# --------------------------------------------------------------------------- #
# Documented sample payloads (from the API docs)                              #
# --------------------------------------------------------------------------- #

# Positions — full envelope, equity row (docs §Positions "Example Success Response").
POSITIONS_ENVELOPE = {
    "stat": "Ok",
    "stCode": 200,
    "data": [
        {
            "actId": "******",
            "prod": "CNC",
            "exSeg": "nse_cm",
            "trdSym": "AXISBANK-EQ",
            "sym": "AXISBANK",
            "qty": "9",
            "buyAmt": "5862.90",
            "sellAmt": "0.00",
            "flBuyQty": "9",
            "flSellQty": "0",
            "brdLtQty": 1,
            "posFlg": "true",
            "sqrFlg": "Y",
            "lotSz": "1",
            "stkPrc": "0.00",
            "hsUpTm": "2022/06/21 15:11:02",
        }
    ],
}

# F&O option position built from the documented field names (optTp/expDt/stkPrc are
# listed in the docs' "Other available fields" for derivatives). Exercises the
# option-type mapping, the strike ×100 de-scaling, and expiry parsing.
FNO_POSITION_ROW = {
    "prod": "NRML",
    "exSeg": "nse_fo",
    "trdSym": "NIFTY25JAN23500CE",
    "sym": "NIFTY",
    "qty": "0",
    "buyAmt": "13182.00",
    "sellAmt": "14079.00",
    "flBuyQty": "65",
    "flSellQty": "65",
    "stkPrc": "2350000",
    "optTp": "CE",
    "expDt": "30-Jan-2025",
    "lotSz": "65",
}

# Trade Book — full envelope, equity row (docs §"5.3. GET Trade Book Response").
TRADEBOOK_ENVELOPE = {
    "stat": "Ok",
    "stCode": 200,
    "data": [
        {
            "nOrdNo": "221007000000354",
            "trdSym": "TCS-EQ",
            "qty": 11,
            "avgPrc": "3194.00",
            "fldQty": 11,
            "flDt": "07-Oct-2022",
            "exOrdId": "1100000000047870",
            "exTm": "07-Oct-2022 13:04:14",
            "prcTp": "L",
            "prod": "CNC",
            "ordDur": "DAY",
            "trnsTp": "B",
            "usrId": "PRABHAT",
        }
    ],
}


# --------------------------------------------------------------------------- #
# _extract_list — the SDK envelope unwrap                                      #
# --------------------------------------------------------------------------- #

def test_extract_list_unwraps_data_key():
    rows = neo_client._extract_list(POSITIONS_ENVELOPE)
    assert len(rows) == 1
    assert rows[0]["trdSym"] == "AXISBANK-EQ"


def test_extract_list_passes_through_bare_list():
    assert neo_client._extract_list([{"a": 1}]) == [{"a": 1}]


def test_extract_list_empty_on_unknown_shape():
    assert neo_client._extract_list({"nope": 1}) == []
    assert neo_client._extract_list(None) == []


# --------------------------------------------------------------------------- #
# _normalize_position                                                          #
# --------------------------------------------------------------------------- #

def test_normalize_equity_position():
    row = neo_client._extract_list(POSITIONS_ENVELOPE)[0]
    out = neo_client._normalize_position(row)

    assert out["symbol"] == "AXISBANK-EQ"
    assert out["underlying"] == "AXISBANK"
    assert out["exchange"] == "NSE"
    assert out["product"] == "CNC"
    assert out["buy_qty"] == 9
    assert out["sell_qty"] == 0
    # 5862.90 / 9 = 651.4333… → truncated/formatted to 2dp
    assert out["buy_avg"] == "651.43"
    assert out["sell_avg"] == "0.00"
    # realised = sellAmt - buyAmt = 0 - 5862.90
    assert out["realized_pnl"] == "-5862.90"
    assert out["net_qty"] == 9
    assert out["opt_type"] is None


def test_normalize_fno_option_position():
    out = neo_client._normalize_position(FNO_POSITION_ROW)

    assert out["symbol"] == "NIFTY25JAN23500CE"
    assert out["underlying"] == "NIFTY"
    assert out["exchange"] == "NSE"
    assert out["opt_type"] == "CALL"          # optTp "CE" -> CALL
    assert out["strike"] == 23500             # stkPrc "2350000" de-scaled ÷100
    assert out["expiry"] == "2025-01-30"      # expDt "30-Jan-2025" -> ISO
    assert out["buy_qty"] == 65
    assert out["sell_qty"] == 65
    assert out["buy_avg"] == "202.80"         # 13182 / 65
    assert out["sell_avg"] == "216.60"        # 14079 / 65
    assert out["realized_pnl"] == "897.00"    # 14079 - 13182
    assert out["net_qty"] == 0


def test_normalize_put_option_type():
    row = {**FNO_POSITION_ROW, "optTp": "PE"}
    assert neo_client._normalize_position(row)["opt_type"] == "PUT"


# --------------------------------------------------------------------------- #
# _normalize_trade — the Phase-2 fix (time/trade_id from documented fields)    #
# --------------------------------------------------------------------------- #

def test_normalize_trade_uses_documented_fields():
    row = neo_client._extract_list(TRADEBOOK_ENVELOPE)[0]
    out = neo_client._normalize_trade(row)

    assert out["symbol"] == "TCS-EQ"
    assert out["side"] == "B"
    assert out["quantity"] == 11
    assert out["price"] == "3194.00"
    assert out["order_id"] == "221007000000354"
    # Phase-2 fixes: no trId/flTm in real Kotak data — fall back to documented names.
    assert out["trade_id"] == "1100000000047870"          # exOrdId
    assert out["time"] == "07-Oct-2022 13:04:14"          # exTm (datetime), not flDt


def test_normalize_trade_prefers_extm_over_fldt():
    # exTm carries the time-of-day; flDt is date-only — exTm must win.
    row = {"trdSym": "X", "trnsTp": "S", "fldQty": 1, "avgPrc": "1.00",
           "nOrdNo": "1", "exOrdId": "9", "flDt": "07-Oct-2022",
           "exTm": "07-Oct-2022 13:04:14"}
    assert neo_client._normalize_trade(row)["time"] == "07-Oct-2022 13:04:14"
