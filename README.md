# Tra cứu độ nhớt nguyên vật liệu

Ứng dụng HTML, CSS, JavaScript và PHP. Dữ liệu nằm trong `storage/materials.sqlite` với sáu cột nghiệp vụ. Bộ đọc mã ZXing được lưu cùng mã nguồn để quét tại trình duyệt.

## Chạy với XAMPP

1. Đặt thư mục `material` trong `htdocs`, bật Apache trong XAMPP rồi mở [trang tra cứu](http://localhost/material/). Apache cần cho phép dùng `.htaccess` để chặn truy cập trực tiếp vào dữ liệu và tệp nguồn.
2. Dùng PHP 8 trở lên với `pdo_sqlite`, `simplexml` và `mbstring`. Excel dùng `zip` hoặc phương án dự phòng `phar` với `zlib`. Cấp quyền ghi cho PHP vào cơ sở dữ liệu, thư mục `storage`, thư mục tải lên tạm và thư mục phiên làm việc.
3. Tệp SQLite đi kèm đã có dữ liệu ban đầu. Khi sao lưu, dùng công cụ sao lưu SQLite hoặc dừng Apache trước khi sao chép tệp này.

## Tra cứu và quét mã

- Gõ toàn bộ hoặc một phần LOT NO hay LVF để tự cập nhật kết quả. Enter gửi mã ngay khi dùng bàn phím hoặc đầu đọc.
- Trên điện thoại, bảng hiển thị LOT NO và độ nhớt. Mở **Chi tiết** trên từng dòng để xem các trường còn lại và cập nhật trạng thái.
- Với đầu đọc USB/Bluetooth ở chế độ bàn phím, chọn ô tra cứu và thiết lập đầu đọc gửi phím Enter sau mỗi mã.
- Bấm **Quét mã** để mở camera sau khi thiết bị hỗ trợ. Đưa mã vạch hoặc QR vào khung để tự tra cứu theo LVF hay LOT NO. Có thể bật đèn nếu camera hỗ trợ, hoặc chọn ảnh có mã.
- Camera trực tiếp yêu cầu HTTPS trên điện thoại và khi truy cập từ các máy khác. Trên máy chạy XAMPP, trình duyệt cũng cho phép dùng camera qua `localhost`. Có thể chọn ảnh có mã khi truy cập qua HTTP.

## Quản lý lô đã dùng hết

- Bấm **Đánh dấu hết** rồi xác nhận để ẩn các dòng thuộc cùng cặp LVF và LOT NO. Bạn có thể tích chọn nhiều lô qua các trang kết quả hoặc tìm đầy đủ một LVF để chọn toàn bộ lô thuộc LVF đó.
- Mở **Tùy chọn** rồi bấm **Hiện cả lô đã dùng hết** để xem và **Khôi phục** các lô cần hiển thị lại. Trạng thái được lưu trong SQLite và áp dụng khi tải lại trang.

## Nhập dữ liệu và xuất Excel

- Chọn **Thêm dữ liệu** để mở bảng nhập trượt từ cạnh phải. LOT NO và độ nhớt là hai trường bắt buộc.
- Trong **Thêm dữ liệu**, mở **Nhập từ Excel** để tải tệp `.xlsx` có sáu tiêu đề ở một hàng gồm Ngày nhập kho, Chủng loại, LVF, LOT NO, Độ nhớt và Số lượng. Ứng dụng ưu tiên tab `DOT NHOT NVL`, sau đó tìm trang tính đầu tiên có đủ cột.
- Bấm **Tải file mẫu Excel** để lấy tệp trống có sẵn sáu tiêu đề. Nhập dữ liệu từ dòng thứ hai, rồi chọn lại tệp để tải lên.
- Ứng dụng điền chủng loại theo vùng ô gộp và chuẩn hóa các ngày nhận diện được thành `dd/mm/yyyy`. Các ô trống được giữ lại. Dòng phải có LVF hoặc LOT NO.
- Nhập lại cùng dữ liệu sẽ giữ nguyên số dòng. Hai dòng cùng LVF và LOT NO nhưng khác dữ liệu ở các cột còn lại được lưu thành hai dòng. Một dòng mới thuộc lô đã dùng hết sẽ kế thừa trạng thái của lô.
- Nút **Tải Excel** trên bảng kết quả tải tất cả các dòng khớp bộ lọc hiện tại. Nút **Tải dữ liệu Excel** trong **Nhập từ Excel** tải toàn bộ lô đang hiển thị mặc định. Để tải cả lô đã dùng hết, bật hiển thị trên bảng rồi bấm **Tải Excel**. LVF và LOT NO được xuất dưới dạng văn bản để giữ số 0 ở đầu.
- Với tệp gần 10 MB, đặt `upload_max_filesize` từ `10M` và `post_max_size` lớn hơn, chẳng hạn `12M`, trong cấu hình PHP.

Khi nâng cấp từ phiên bản dùng mã linh kiện, ứng dụng giữ bảng `materials_before_lvf` làm bản sao và đối chiếu LVF với `DO NHOT NVL.xlsx`. Dòng không khớp với dữ liệu nguồn sẽ để trống LVF.
