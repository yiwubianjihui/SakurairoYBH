<?php

declare(strict_types=1);
//TODO: 打个标记 下次一定改静态类（
namespace Sakura\API;

class Captcha
{
    private $captchaText;
    private $captchaResult;
    private bool $numericLogin;
    private bool $accountMath;

    /**
     * CAPTCHA constructor.
     */
    public function __construct(bool $numericLogin = false, bool $accountMath = false)
    {
        $this->captchaText = '';
        $this->captchaResult = '';
        $this->numericLogin = $numericLogin;
        $this->accountMath = !$numericLogin && $accountMath;
    }

    /**
     * create_captcha
     *
     * @return void
     */
    private function create_captcha(): void
    {
        if ($this->numericLogin) {
            $this->captchaText = sprintf('%06d', random_int(0, 999999));
            $this->captchaResult = $this->captchaText;
            return;
        }

        $n1 = $this->accountMath ? random_int(1,20) : mt_rand(10,99);
        $n2 = $this->accountMath ? random_int(1,20) : mt_rand(10,99);
        if (mt_rand(0, 1)) {
            //加法
            $this->captchaText = "{$n1}+{$n2}=?";
            $this->captchaResult = $n1 + $n2;
        } else {
            //减法(避免负数)
            $min = min($n1, $n2);
            $max = max($n1, $n2);
            $this->captchaText = "{$max}-{$min}=?";
            $this->captchaResult = $max - $min;
        }
    }

    /**
     * crypt_captcha
     *
     * @return string
     */
    private function crypt_captcha(): string
    {
        //return md5($this->captchCode);
        return password_hash($this->captchaResult, PASSWORD_DEFAULT);
        // return wp_hash_password($this->captchCode);
    }

    /**
     * verify_captcha
     *
     * @param  string $captcha
     * @param  string $hash
     * @return bool
     */
    public function verify_captcha(string $captcha, string $hash): bool
    {
        //return md5($captcha) == $hash ? true : false;
        return password_verify($captcha, $hash);
        // return wp_check_password($captcha, $hash);
    }

    /**
     * create_captcha_img
     *
     * @return array
     */
    public function create_captcha_img(): array
    {
        //动态计算验证码难度
        $level = iro_opt('iro_captcha_level') / 100;
        $conf = array(
          'noise' => (int)(700 + 500 * $level),
          'curves' => (int)(8 + 6 * $level),
          'quality' => (int)(100 - 40 * $level)
        );
        if ($this->numericLogin || $this->accountMath) {
            $conf = array(
                'noise' => (int) (240 + 140 * $level),
                'curves' => (int) (3 + 2 * $level),
                'quality' => 92,
            );
        }
        
        //创建验证码
        $this->create_captcha();
        // 自 wordpress 6.4.0 起，弃用了STYLESHEETPATH定义. 为确保子主题能正常使用，应当使用get_template_directory()接口
        $font = get_template_directory() . '/inc/KumoFont.ttf';
        
        //创建画布
        $image = imagecreatetruecolor(210, 60);
        //填充背景色
        $color = imagecolorallocate($image, mt_rand(200, 255), mt_rand(200, 255), mt_rand(200, 255));
        imagefill($image, 0, 0, $color);

        //绘制文字
        $chars = str_split($this->captchaText);
        for ($i = 0; $i < count($chars); $i++) {
            $char = $chars[$i];
            $color = imagecolorallocate($image, mt_rand(0, 150), mt_rand(0, 150), mt_rand(0, 150));
            $x = 30 * $i + 10;
            $y = 30 + mt_rand(-5, 5);
            if ($this->numericLogin) {
                $ink = mt_rand(24, 82);
                $color = imagecolorallocate($image, $ink, $ink, $ink);
                $x = 18 + 29 * $i;
                $y = 37 + mt_rand(-3, 3);
                $size = 24;
                $angle = mt_rand(-7, 7);
            } elseif ($this->accountMath) {
                $color = imagecolorallocate($image, 19, 48, 84);
                $x = (int)((210-count($chars)*26)/2) + $i*26;
                $y = 40 + mt_rand(-2, 2);
                $size = 23;
                $angle = ctype_digit($char) ? mt_rand(-6,6) : 0;
            } else {
                // 加减符号不倾斜，并加大字体。
                $size = ($i === 2) ? 30 : 20;
                $angle = ($i === 2) ? 0 : mt_rand(-25, 25);
            }
            // FreeType on Windows may not resolve a theme installed under a Unicode path.
            $drawn = function_exists('imagettftext') && is_readable($font)
                && false !== @imagettftext($image, $size, $angle, $x, $y, $color, $font, $char);
            if (!$drawn) {
                $glyph = imagecreatetruecolor(10, 16);
                $bg = imagecolorallocate($glyph, 255, 255, 255);
                imagefill($glyph, 0, 0, $bg);
                imagecolortransparent($glyph, $bg);
                imagestring($glyph, 5, 0, 0, $char, $color);
                imagecopyresized($image, $glyph, $x, max(5, $y-27), 0, 0, 19, 31, 10, 16);
                unset($glyph);
            }
        }
        
        //添加噪点
        for ($i = 0; $i < $conf['noise']; $i++) {
            $color = imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
            imagesetpixel($image, mt_rand(0, 210), mt_rand(0, 60), $color);
        }
        
        // 添加贝塞尔曲线
        for ($i = 0; $i < $conf['curves']; $i++) {
            $color = ($this->numericLogin || $this->accountMath)
                ? imagecolorallocate($image, 161, 169, 178)
                : imagecolorallocate($image, mt_rand(50, 150), mt_rand(50, 150), mt_rand(50, 150));
            
            // 贝塞尔曲线控制点
            $x1 = mt_rand(0, 210);
            $x2 = mt_rand(0, 210);
            $cx1 = mt_rand(0, 210);
            $cx2 = mt_rand(0, 210);
            $y1 = mt_rand(0, 60);
            $y2 = mt_rand(0, 60);
            $cy1 = mt_rand(0, 60);
            $cy2 = mt_rand(0, 60);
            
            // 绘制贝塞尔曲线
            for ($t = 0; $t <= 1; $t += 0.01) {
                $xt = (int)((1 - $t) * (1 - $t) * (1 - $t) * $x1 + 3 * (1 - $t) * (1 - $t) * $t * $cx1 + 3 * (1 - $t) * $t * $t * $cx2 + $t * $t * $t * $x2);
                $yt = (int)((1 - $t) * (1 - $t) * (1 - $t) * $y1 + 3 * (1 - $t) * (1 - $t) * $t * $cy1 + 3 * (1 - $t) * $t * $t * $cy2 + $t * $t * $t * $y2);
                imagesetpixel($image, $xt, $yt, $color);
            }
        }
        //启用高斯模糊，进一步降低清晰度
        if (!$this->numericLogin && !$this->accountMath) {
            imagefilter($image, IMG_FILTER_GAUSSIAN_BLUR);
        }
        
        $timestamp = time();
        if ($this->numericLogin || $this->accountMath) {
            $nonce = bin2hex(random_bytes(16));
            $answer = $this->login_answer((string)$this->captchaResult, $timestamp, $nonce);
            $id = $nonce . '.' . password_hash($answer, PASSWORD_DEFAULT);
        } else {
            $this->captchaResult .= $timestamp;
            $id = $this->crypt_captcha();
        }
        //打开缓存区
        ob_start();
        //降低图片质量
        imagejpeg($image, null, $conf['quality']);
        //输出图片
        $captchaimg =  ob_get_contents();
        //销毁缓存区
        ob_end_clean();
        //销毁图片(释放资源)
        unset($image);
        // 以json格式输出
        $mime = 'image/jpeg';
        $captchaimg = 'data:' . $mime . ';base64,' . base64_encode($captchaimg);
        return [
            'code' => 0,
            'data' => $captchaimg,
            'msg' => '',
            'id' => $id,
            'time' => $timestamp,
        ];
    }

    private function login_answer(string $captcha, int $timestamp, string $nonce): string
    {
        $scope = $this->numericLogin ? 'login' : 'account';
        return hash_hmac('sha256', "ybh-$scope-captcha:$nonce:$timestamp:$captcha", wp_salt('auth'));
    }

    /**
     * check_captcha
     *
     * @param  string $captcha
     * @return array
     */
    public function check_captcha(string $captcha, int $timestamp, string $id): array
    {
        $currentTime = time();
        $account = $this->numericLogin || $this->accountMath;
        $timeThreshold = $currentTime - ($account ? 300 : 60);
        $idPattern = $account ? '/\A([a-f0-9]{32})\.([\w$.\/]+)\z/' : '/\A[\w$.\/]+\z/';
        $answerPattern = $this->numericLogin ? '/\A[0-9]{6}\z/' : '/\A(?:(?!199)(?:[1-9]\d?|1\d{2}|0))\z/';
        if (!preg_match($idPattern, $id, $parts) || !ctype_digit((string) $timestamp)) {
            $code = 3;
            $msg = __('Bad Request.',"sakurairo");//非法请求
        } elseif (!preg_match($answerPattern, $captcha)) {
            $code = 3;
            $msg = __("Look like you forgot to enter the captcha.","sakurairo");//请输入正确的验证码!
        } elseif ($timestamp < $timeThreshold) {
            $code = 2;
            $msg =  __("Captcha timeout.","sakurairo");//超时!
        } elseif ($timestamp >= $timeThreshold && $timestamp <= $currentTime) {
            $answer = $account ? $this->login_answer($captcha, $timestamp, $parts[1]) : $captcha . $timestamp;
            $hash = $account ? $parts[2] : $id;
            if ($this->verify_captcha($answer, $hash)) {
                $code = 5;
                $msg = __("Captcha check passed.","sakurairo");//'验证码正确!'
            } else {
                $code = 1;
                $msg = __("Captcha incorrect.","sakurairo");//'验证码错误!'
            }
        } else {
            $code = 1;
            $msg = __("An error has occurred.","sakurairo");//'错误!'
        }
        return [
            'code' => $code,
            'data' => '',
            'msg' => $msg
        ];
    }
}
