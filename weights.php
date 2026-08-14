<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Bobot AHP - ZonasiKota</title>
  <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="page">
  <main class="card">
    <a href="index.php">← Kembali ke peta</a>

    <h1>Bobot AHP per Zona</h1>

    <p>
      Ubah tingkat kepentingan kriteria. Nilai di bawah 1 berarti kriteria kiri
      kurang penting daripada kriteria kanan. Sistem menolak matriks dengan CR
      lebih dari 0,1.
    </p>

    <label>
      Jenis zona
      <select id="zone"></select>
    </label>

    <form id="weightForm">
      <table>
        <thead>
          <tr>
            <th>Kriteria kiri</th>
            <th>Nilai</th>
            <th>Kriteria kanan</th>
          </tr>
        </thead>
        <tbody id="pairs"></tbody>
      </table>

      <button type="submit">Simpan dan cek CR</button>
      <p id="message"></p>
    </form>
  </main>

  <script src="assets/js/weights.js"></script>
</body>
</html>