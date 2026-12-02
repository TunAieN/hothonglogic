$ErrorActionPreference = 'Stop'
$target = (Resolve-Path 'OUTPUT/Bao_cao_DATN_da_chinh.docx').Path
$app = New-Object -ComObject Word.Application
$doc = $null
try {
    $app.Visible = $false
    $app.DisplayAlerts = 0
    $app.AutomationSecurity = 3
    $doc = $app.Documents.Open($target)
    for ($pass=0; $pass -lt 3; $pass++) {
        $doc.Repaginate()
        foreach ($toc in $doc.TablesOfContents) { $toc.Update() }
        foreach ($list in $doc.TablesOfFigures) {
            $list.Update()
            $list.Range.Font.Size = 13
            $list.Range.Font.Name = 'Times New Roman'
            $tail = $list.Range.Paragraphs.Last.Range
            foreach ($candidate in @($tail,$tail.Next(4,1))) {
                if ($null -ne $candidate -and $candidate.Text -notmatch '[\p{L}\p{N}]') {
                    $candidate.Font.Size = 1
                    $candidate.ParagraphFormat.SpaceBefore = 0
                    $candidate.ParagraphFormat.SpaceAfter = 0
                    $candidate.ParagraphFormat.LineSpacingRule = 4
                    $candidate.ParagraphFormat.LineSpacing = 1
                }
            }
        }
    }
    $doc.Repaginate()
    $doc.Save()
    $doc.ExportAsFixedFormat([IO.Path]::ChangeExtension($target,'pdf'),17)
    "Pages $($doc.ComputeStatistics(2)); TOC $($doc.TablesOfContents.Count); lists $($doc.TablesOfFigures.Count)"
} finally {
    if ($null -ne $doc) { $doc.Close(0) }
    $app.Quit()
}
