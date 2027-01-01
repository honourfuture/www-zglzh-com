-- 全量核对后运行。unchecked、changed、missing、count_mismatch 均须为 0，并核对 excluded 的原因。
SELECT COUNT(*) AS approved,
       COUNT(CASE WHEN m.vod_id IS NULL THEN 1 END) AS unchecked,
       COUNT(CASE WHEN m.fingerprint<>MD5(CONCAT_WS(CHAR(31),v.type_id_1,v.type_id,v.vod_status,v.vod_time,v.vod_name,
           v.vod_lock,v.vod_copyright,v.vod_pwd,v.vod_pwd_play,v.vod_jumpurl,v.vod_points,v.vod_points_play,
           v.vod_play_from,v.vod_year,v.vod_pubdate,v.vod_remarks,v.vod_state,v.vod_area,v.vod_class)) THEN 1 END) AS changed,
       COUNT(CASE WHEN m.eligible=0 THEN 1 END) AS excluded,
       COUNT(CASE WHEN m.eligible=1 THEN 1 END) AS eligible,
       COUNT(CASE WHEN m.eligible=1 AND (m.covered=0 OR t.vod_id IS NULL) THEN 1 END) AS missing,
       COUNT(CASE WHEN m.active_count<>COALESCE(t.active_count,0) THEN 1 END) AS count_mismatch
FROM mac_vod v
LEFT JOIN mac_vod_longtail_movie m ON m.vod_id=v.vod_id
LEFT JOIN (
    SELECT vod_id,COUNT(*) AS active_count FROM mac_vod_longtail WHERE status=1 GROUP BY vod_id
) t ON t.vod_id=v.vod_id
WHERE v.type_id_1=1 AND v.vod_status=1;
