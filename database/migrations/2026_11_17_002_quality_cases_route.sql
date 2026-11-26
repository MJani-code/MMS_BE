-- Register the frontend route and grant it to roles with permission 17.
-- Existing route permissions are not changed.
INSERT INTO routes (path, description, title_hu, icon, is_active)
SELECT '/admin/quality-cases', 'Claims and complaints', 'Kárügyek és reklamációk',
       'mdi-file-document-alert-outline', 1
WHERE NOT EXISTS (SELECT 1 FROM routes WHERE path = '/admin/quality-cases');

INSERT INTO role_routes (role_id, route_id, is_visible)
SELECT DISTINCT rp.role_id, r.id, 1
FROM role_permissions rp
JOIN routes r ON r.path = '/admin/quality-cases'
WHERE rp.permission_id = 17
  AND NOT EXISTS (
      SELECT 1 FROM role_routes rr
      WHERE rr.role_id = rp.role_id AND rr.route_id = r.id
  );
