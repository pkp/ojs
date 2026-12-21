# DOAJ schema files

Local copy of the ISO 639-2b language codes schema, so that DOAJ XML exports can be
validated without fetching it from DOAJ.

- Source: <http://www.doaj.org/static/doaj/iso_639-2b.xsd>
- Downloaded: 2026-12-09

`../doajArticles.xsd` imports this file by its source URL. `DOAJExportPlugin::exportXML()`
installs a libxml external entity loader while it exports. It serves that URL from this
directory, so `doajArticles.xsd` doesn't need to be edited.

## Updating

Download the file again from the source URL, replacing the one here. If DOAJ changes the
URL that `doajArticles.xsd` imports, update `DOAJExportPlugin::ISO_639_2B_XSD_URL` to match.
