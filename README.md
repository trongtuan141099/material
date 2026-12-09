# Tra cứu độ nhớt nguyên vật liệu

Ứng dụng HTML, CSS, JavaScript và PHP. Dữ liệu nằm trong `storage/materials.sqlite` với tám cột nghiệp vụ. Bộ đọc mã ZXing được lưu cùng mã nguồn để quét tại trình duyệt.

## Chạy với XAMPP

1. Đặt thư mục `material` trong `htdocs`, bật Apache trong XAMPP rồi mở [trang tra cứu](http://localhost/material/). Apache cần cho phép dùng `.htaccess` để chặn truy cập trực tiếp vào dữ liệu và tệp nguồn.
2. Dùng PHP 8 trở lên với `pdo_sqlite`, `zip`, `simplexml`, `xmlwriter` và `mbstring`. Cấp quyền ghi cho thư mục `storage` và các thư mục tạm và phiên làm việc của PHP.
3. Tệp SQLite đi kèm đã có dữ liệu ban đầu. Khi sao lưu, dùng công cụ sao lưu SQLite hoặc dừng Apache trước khi sao chép tệp này.

## Tra cứu và quét mã

- Gõ toàn bộ hoặc một phần mã linh kiện hay LOT NO, rồi nhấn **Tra cứu**.
- Với đầu đọc USB/Bluetooth ở chế độ bàn phím, chọn ô tra cứu và thiết lập đầu đọc gửi phím Enter sau mỗi mã.
- Bấm **Quét mã** để dùng camera hoặc chọn ảnh. Nội dung mã vạch hoặc QR phải là mã linh kiện hay LOT NO. Ứng dụng tìm chính xác nội dung đã quét và hiển thị mọi dòng khớp.
- Camera trực tiếp yêu cầu HTTPS trên điện thoại và khi truy cập từ các máy khác. Trên máy chạy XAMPP, trình duyệt cũng cho phép dùng camera qua `localhost`. Có thể chọn ảnh có mã khi truy cập qua HTTP.

## Nhập và xuất Excel

- Chọn **Nhập Excel** để tải tệp `.xlsx` có đủ tám tiêu đề ở một hàng. Tệp gốc dùng tab `DOT NHOT NVL`. Các tệp khác dùng tab này nếu có đủ tiêu đề, hoặc trang tính đầu tiên có đủ tiêu đề.
- Ứng dụng lấy các giá trị đã lưu trong tám cột, điền chủng loại theo vùng ô gộp và chuẩn hóa các ngày nhận diện được thành `dd/mm/yyyy`. Các ô trống được giữ lại. Dòng phải có ít nhất mã linh kiện hoặc LOT NO.
- Nhập lại cùng dữ liệu sẽ giữ nguyên số dòng. Hai dòng có cùng mã và cùng LOT NO nhưng khác nội dung được lưu thành hai dòng.
- Nút **Xuất Excel** tải tất cả kết quả của bộ lọc hiện tại. Xóa bộ lọc để xuất toàn bộ dữ liệu. Mã linh kiện và LOT NO được xuất dưới dạng văn bản để giữ số 0 ở đầu.
- Với tệp gần 10 MB, đặt `upload_max_filesize` từ `10M` và `post_max_size` lớn hơn, chẳng hạn `12M`, trong cấu hình PHP.
