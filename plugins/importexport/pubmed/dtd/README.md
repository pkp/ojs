# PubMed 2.8 DTD

Local copy of the PubMed journal article DTD, version 2.8, so that PubMed XML exports can be
validated without fetching the DTD from NCBI.

- Source: <https://dtd.nlm.nih.gov/ncbi/pubmed/in/>
- Documentation: <https://www.ncbi.nlm.nih.gov/books/NBK3828/>
- Public identifier: `-//NLM//DTD PubMed 2.8//EN`
- System identifier: `https://dtd.nlm.nih.gov/ncbi/pubmed/in/PubMed.dtd`
- Last changed by NCBI: 13 October 2021
- Downloaded: 2026-12-08

These are the identifiers written to the DOCTYPE by `ArticlePubMedXmlFilter`.
`PubMed.dtd` describes itself as "PubMed Journal Article DTD Version 3.0" in its first
comment, but its change log and the public identifier above both name version 2.8.

## Layout

NCBI publishes the files individually rather than as a package. They're stored here at
the same relative paths as at the source URL. `PubMed.dtd` is the driver; it pulls in
`mathml-in-pubmed.mod` and `pubmedchars/ISOchars.ent` by relative path, and
`mathml-in-pubmed.mod` in turn loads the MathML 3 DTD (`mathml3.dtd`,
`mathml3-qname1.mod`, `mathml/`) and the ISO character entity sets (`iso8879/`,
`iso9573-13/`).

## Validating against this copy

`PubMedExportPlugin::executeExportFilter()` installs a libxml external entity loader
while the export filter runs. It serves any URL under
`https://dtd.nlm.nih.gov/ncbi/pubmed/in/` from this directory, so the exported
DOCTYPE can keep pointing at NCBI.

## Licences

- `PubMed.dtd`, `mathml-in-pubmed.mod` and `pubmedchars/ISOchars.ent` are published by
  NCBI and carry no licence statement.
- `mathml3.dtd` and `mathml3-qname1.mod` are Copyright © 1998-2010 W3C®, and may be copied
  provided the copyright notice in each file is kept.
- The ISO entity sets carry their own notices (e.g. `iso8879/isonum.ent`), which must be
  kept in all copies.

## Updating

Download every file again from the source URL into the same paths, replacing what is
here. If NCBI publishes a new version with a different public identifier, update the
DOCTYPE in `ArticlePubMedXmlFilter` to match.
