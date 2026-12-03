# Toñito: publicación manual desde GitHub

Componente: backend. No hay ejecución por push, cron ni pull request. El valor predeterminado es check, de solo lectura. La PC puede estar apagada: el trabajo corre en un runner hospedado por GitHub.

## Desde el celular

1. Abre este repositorio en github.com con tu cuenta. Si no aparece Actions, usa el menú o solicita la vista de escritorio.
2. Actions → Toñito - publicación manual → Run workflow. Mantén Branch: main.
3. Para comprobar acceso, elige operation: check y pulsa Run workflow. No escribe en el sitio ni ejecuta migraciones.
4. Para publicar un cambio ya subido y revisado en main, elige deploy y escribe PUBLICAR en confirmation. Se compila el commit seleccionado por la ejecución, se guarda respaldo y se publica únicamente este componente.
5. Abre la ejecución. En Summary queda el SHA publicado y el identificador backup. Guárdalo.
6. Si necesitas restaurar, Run workflow → rollback → confirmation: REVERTIR → backup_id: identificador guardado. Los respaldos de frontend y backend son independientes.

## Límites

La llave es exclusiva de este repositorio y entorno tonito-production. Solo se permite main. El usuario SSH no obtiene consola, SFTP, túneles ni acceso al .env; solo check/upload/deploy/rollback mediante un gateway instalado por el administrador. La identidad ED25519 del servidor está fijada en .github/deploy/known_hosts y no se usa ssh-keyscan como fuente de confianza. No cambies esa clave sin verificarla por un canal administrativo.

Los builds no reciben la llave de producción. Las acciones están fijadas a commits y GITHUB_TOKEN solo tiene contents: read. Las llaves privadas se guardan cifradas como secretos del entorno y solo se escriben temporalmente con permiso 0600 en el runner; el cliente no las imprime y las elimina al terminar.

Los ayudantes de servidor en .github/deploy/server son una copia auditable. Publicar un commit no los reinstala ni amplía permisos; eso requiere una tarea administrativa separada.

## Respaldos y migraciones

Los respaldos se guardan en /var/backups/tonito/actions/backend/<backup_id>, fuera del sitio y sin acceso del usuario de despliegue. La publicación conserva archivos antiguos de frontend para pestañas que sigan usando la versión previa. El backend preserva .env, storage y archivos de usuarios. No hay borrado automático de respaldos.

No se ejecutan migraciones automáticamente. Si el cambio requiere nuevas tablas/columnas, no publiques todavía: solicita preparar ese cambio concreto con respaldo de base de datos, rutas exactas de migración y una estrategia de reversión de datos. La reversión aquí restaura archivos y cachés; no deshace cambios de base de datos.

La configuración inicial se valida exclusivamente con check. No se ha validado un despliegue real ni una reversión contra producción.

Referencias: https://docs.github.com/en/actions/how-tos/managing-workflow-runs-and-deployments/managing-workflow-runs/manually-running-a-workflow y https://docs.github.com/en/actions/reference/security/secure-use .
