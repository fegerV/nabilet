"""Декодировать QR из PDF: растеризовать первую страницу и прочитать OpenCV.

Независимая проверка печатной версии билета: QR должен читаться не только
в PNG рендерера, но и после печати в PDF. Если pymupdf/OpenCV недоступны,
скрипт возвращает код 3 — PHPUnit пропускает тест, а не падает по среде.
"""
import sys

try:
    import cv2
    import numpy
    import pymupdf as fitz
except ImportError:
    sys.exit(3)

doc = fitz.open(sys.argv[1])
if doc.page_count == 0:
    sys.exit(4)

# OpenCV QRCodeDetector чувствителен к размеру модуля после растеризации:
# на 3x код может не находиться, а на 6x тот же PDF читается. Пробуем
# несколько масштабов, но всегда декодируем именно отрисованную страницу.
#
# OpenCV QRCodeDetector на плотном QR иногда не находит код на ВСЕЙ странице,
# хотя он чёткий и читается, если подать область вокруг него. Это давало
# ложные падения E2E (QR в PDF корректен, декодер — нет). Поэтому кроме полной
# страницы пробуем несколько областей, где обычно расположен QR. Страницу
# рендерим один раз на масштаб и вырезаем координаты из полученного растра.
REGIONS = (
    ('full', 0.0, 0.0, 1.0, 1.0),
    ('lower', 0.0, 0.5, 1.0, 1.0),
    ('bottom', 0.15, 0.55, 0.85, 0.95),
    ('qr', 0.3, 0.65, 0.7, 0.87),
)

decoded = ''
detector = cv2.QRCodeDetector()
for scale in (3, 4, 5, 6, 8):
    pix = doc[0].get_pixmap(matrix=fitz.Matrix(scale, scale), alpha=False)
    raw = numpy.frombuffer(pix.samples, dtype='uint8').reshape(pix.height, pix.width, pix.n)
    image = cv2.cvtColor(raw[:, :, :3], cv2.COLOR_RGB2BGR)
    if image is None:
        sys.exit(5)
    height, width = image.shape[:2]
    for _, x0, y0, x1, y1 in REGIONS:
        crop = image[int(y0 * height):int(y1 * height), int(x0 * width):int(x1 * width)]
        decoded, _, _ = detector.detectAndDecode(crop)
        if decoded:
            break
    if decoded:
        break
if not decoded:
    sys.exit(6)
sys.stdout.write(decoded)
