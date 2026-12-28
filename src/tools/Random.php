<?php

namespace wise\support\tools;

/**
 * 随机生成类
 *
 * 【安全边界 / 非 CSPRNG】本类随机数基于 mt_rand / uniqid / str_shuffle，
 * 可预测、熵不足，仅供非安全用途（如随机展示串、抽奖演示、临时标识）。
 * 【严禁】用于 token / 密钥 / 口令 / CSRF 令牌 / 会话 ID 等安全凭据；
 * 此类用途必须使用 random_bytes（PHP 内置 CSPRNG）或
 * {@see \wise\support\env\EnvValueGenerator}（安装期密钥播种）。
 */
class Random
{

    /**
     * 生成数字和字母
     *
     * @param int $len 长度
     * @return string
     */
    public static function alnum($len = 6)
    {
        return self::build('alnum', $len);
    }

    /**
     * 仅生成字符
     *
     * @param int $len 长度
     * @return string
     */
    public static function alpha($len = 6)
    {
        return self::build('alpha', $len);
    }

    /**
     * 生成指定长度的随机数字
     *
     * @param int $len 长度
     * @return string
     */
    public static function numeric($len = 4)
    {
        return self::build('numeric', $len);
    }

    /**
     * 数字和字母组合的随机字符串
     *
     * @param int $len 长度
     * @return string
     */
    public static function nozero($len = 4)
    {
        return self::build('nozero', $len);
    }

    /**
     * 能用的随机数生成
     * @param string $type 类型 alpha/alnum/numeric/nozero/unique/md5/encrypt/sha1
     * @param int $len 长度
     * @return string
     */
    public static function build($type = 'alnum', $len = 8)
    {
        switch ($type) {
            case 'alpha':
            case 'alnum':
            case 'numeric':
            case 'nozero':
                $pools = [
                    'alpha'   => 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ',
                    'alnum'   => '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ',
                    'numeric' => '0123456789',
                    'nozero'  => '123456789',
                ];
                $pool  = $pools[$type] ?? '';
                if ($pool === '' || $len < 1) {
                    return '';
                }
                return substr(str_shuffle(str_repeat($pool, (int) ceil($len / strlen($pool)))), 0, $len);
            case 'unique':
            case 'md5':
                return md5(uniqid((string) mt_rand()));
            case 'encrypt':
            case 'sha1':
                return sha1(uniqid((string) mt_rand(), true));
            default:
                return self::build('alnum', $len);
        }
    }

    /**
     * 根据数组元素的概率获得键名
     *
     * @param array $ps array('p1'=>20, 'p2'=>30, 'p3'=>50);
     * @param int $num 默认为1,即随机出来的数量
     * @param bool $unique 默认为true,即当num>1时,随机出的数量是否唯一
     * @return mixed 当num为1时返回键名,反之返回一维数组
     */
    public static function lottery($ps, $num = 1, $unique = true)
    {
        if (!$ps) {
            return $num == 1 ? '' : [];
        }
        if ($num >= count($ps) && $unique) {
            $res = array_keys($ps);
            return $num == 1 ? $res[0] : $res;
        }
        $max_exp = 0;
        $res     = [];
        foreach ($ps as $key => $value) {
            $value = (string) $value;
            $dotPos = stripos($value, ".");
            if ($dotPos !== false) {
                $value = substr($value, 0, $dotPos + 6);
            }
            $exp = 0;
            $chr = strchr($value, '.');
            if ($chr !== false) {
                $exp = strlen($chr) - 1;
            }
            if ($exp > $max_exp) {
                $max_exp = $exp;
            }
        }
        $pow_exp = (int) pow(10, $max_exp);
        foreach ($ps as $key => $value) {
            $ps[$key] = (int) round((float) $value * $pow_exp);
        }
        $pro_sum = array_sum($ps);
        if ($pro_sum < 1) {
            return $num == 1 ? '' : [];
        }
        for ($i = 0; $i < $num; $i++) {
            if ($pro_sum < 1) {
                break;
            }
            $rand_num    = mt_rand(1, $pro_sum);
            $pickedKey   = null;
            $pickedValue = 0;
            foreach ($ps as $key => $value) {
                if ($rand_num <= $value) {
                    $pickedKey   = $key;
                    $pickedValue = $value;
                    break;
                }
                $rand_num -= $value;
            }
            if ($pickedKey === null) {
                break;
            }
            if ($num == 1) {
                return $pickedKey;
            }
            $res[$i] = $pickedKey;
            if ($unique) {
                $pro_sum -= $pickedValue;
                unset($ps[$pickedKey]);
            }
        }
        return $res;
    }

    /**
     * 获取全球唯一标识
     * @return string
     */
    public static function uuid()
    {
        $chars = md5(uniqid((string) mt_rand(), true));
        $uuid = substr ( $chars, 0, 8 ) . '-'
            . substr ( $chars, 8, 4 ) . '-'
            . substr ( $chars, 12, 4 ) . '-'
            . substr ( $chars, 16, 4 ) . '-'
            . substr ( $chars, 20, 12 );
        return $uuid ;
    }
}
