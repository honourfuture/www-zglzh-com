-- 为已启用年份筛选的视频分类添加 2026。子分类的空列表用于继承父分类。
UPDATE mac_type
SET type_extend = JSON_SET(
    type_extend,
    '$.year',
    CONCAT('2026,', JSON_UNQUOTE(JSON_EXTRACT(type_extend, '$.year')))
)
WHERE type_mid = 1
  AND JSON_VALID(type_extend)
  AND JSON_TYPE(JSON_EXTRACT(type_extend, '$.year')) = 'STRING'
  AND TRIM(JSON_UNQUOTE(JSON_EXTRACT(type_extend, '$.year'))) <> ''
  AND FIND_IN_SET('2026', REPLACE(JSON_UNQUOTE(JSON_EXTRACT(type_extend, '$.year')), ' ', '')) = 0;
