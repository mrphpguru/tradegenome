-- WS SHADOW validation: compare the ws_shadow capture against the polled (kotak/smartapi) capture.
-- Run after a live session with ws_shadow_smartapi.py running alongside polling.
-- Pass the underlying/date by editing the @u / @d vars. Goal: WS must MATCH polling before we trust it.

SET @u := 'NIFTY';
SET @d := CURDATE();

-- 1. Coverage: minutes captured by each source (WS should have >= polling, and no gaps).
SELECT source,
       COUNT(DISTINCT captured_at) AS minutes,
       MIN(TIME(captured_at)) AS first_t, MAX(TIME(captured_at)) AS last_t,
       ROUND(AVG(leg_count)) AS avg_legs
FROM option_chain_captures
WHERE underlying = @u AND DATE(captured_at) = @d AND source IN ('kotak','smartapi','ws_shadow')
GROUP BY source;

-- 2. Per-strike OI agreement at a spot-check minute: WS vs polling, side by side.
--    Big deltas = WS aggregation is wrong; tiny deltas = WS trustworthy. (Edit the minute.)
SET @minute := (SELECT MAX(captured_at) FROM option_chain_captures
                WHERE underlying=@u AND DATE(captured_at)=@d AND source='ws_shadow');
SELECT p.strike,
       poll.ce_oi AS poll_ce_oi, ws.ce_oi AS ws_ce_oi, (ws.ce_oi - poll.ce_oi) AS ce_oi_delta,
       poll.pe_oi AS poll_pe_oi, ws.pe_oi AS ws_pe_oi, (ws.pe_oi - poll.pe_oi) AS pe_oi_delta
FROM (SELECT DISTINCT strike FROM option_chain_strikes s
      JOIN option_chain_captures c ON c.id=s.capture_id
      WHERE c.underlying=@u AND c.captured_at=@minute) p
LEFT JOIN (SELECT s.strike, s.ce_oi, s.pe_oi FROM option_chain_strikes s JOIN option_chain_captures c ON c.id=s.capture_id
           WHERE c.underlying=@u AND c.captured_at=@minute AND c.source='ws_shadow') ws ON ws.strike=p.strike
LEFT JOIN (SELECT s.strike, s.ce_oi, s.pe_oi FROM option_chain_strikes s JOIN option_chain_captures c ON c.id=s.capture_id
           WHERE c.underlying=@u AND c.captured_at=@minute AND c.source IN('kotak','smartapi')) poll ON poll.strike=p.strike
ORDER BY ABS(IFNULL(ws.ce_oi,0)-IFNULL(poll.ce_oi,0)) + ABS(IFNULL(ws.pe_oi,0)-IFNULL(poll.pe_oi,0)) DESC
LIMIT 20;
